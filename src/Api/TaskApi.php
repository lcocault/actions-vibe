<?php

declare(strict_types=1);

namespace App\Api;

use App\Task\Category;
use App\Task\CycleException;
use App\Task\DependencyRepository;
use App\Task\InvalidTransitionException;
use App\Task\ProjectRepository;
use App\Task\SchedulingPersistence;
use App\Task\Status;
use App\Task\Task;
use App\Task\TaskRepository;
use App\Task\ValidationException;
use JsonException;

/**
 * API REST JSON des tâches (`/api/tasks`). Indépendante de HTTP/SAPI : `handle()` reçoit
 * la méthode, le chemin, la query string décodée et le corps brut, et retourne la réponse.
 */
final class TaskApi
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly DependencyRepository $dependencies,
        private readonly ProjectRepository $projects,
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{status:int,headers:array<string,string>,body:?array<string,mixed>}
     */
    public function handle(string $method, string $path, array $query = [], string $rawBody = ''): array
    {
        if (!preg_match('#^/api(/v1)?/tasks(?:/([^/]+))?/?$#', $path, $m)) {
            return $this->error(404, 'not_found', 'Ressource inconnue.');
        }
        $legacy = ($m[1] ?? '') === '';
        $idSegment = $m[2] ?? null;
        if ($idSegment !== null && !ctype_digit($idSegment)) {
            return $this->error(404, 'not_found', 'Tâche introuvable.');
        }

        $method = strtoupper($method);
        try {
            if ($idSegment === null) {
                return match ($method) {
                    'GET' => $this->list($query, $legacy),
                    'POST' => $this->create($this->decode($rawBody), $legacy),
                    default => $this->methodNotAllowed(['GET', 'POST']),
                };
            }
            $id = (int) $idSegment;
            return match ($method) {
                'GET' => $this->show($id, $legacy),
                'PUT' => $this->update($id, $this->decode($rawBody), true, $legacy),
                'PATCH' => $this->update($id, $this->decode($rawBody), false, $legacy),
                'DELETE' => $this->delete($id),
                default => $this->methodNotAllowed(['GET', 'PUT', 'PATCH', 'DELETE']),
            };
        } catch (BadRequestException $e) {
            return $this->error(400, 'bad_request', $e->getMessage());
        } catch (ValidationException $e) {
            return $this->error(422, 'validation_failed', 'Données invalides.', $e->errors);
        } catch (InvalidTransitionException $e) {
            return $this->error(409, 'invalid_transition', $e->getMessage());
        } catch (CycleException $e) {
            return $this->error(409, 'dependency_cycle', $e->getMessage(), ['path' => $e->path]);
        }
    }

    /** @param array<string,mixed> $query */
    private function list(array $query, bool $legacy): array
    {
        $errors = [];
        $category = null;
        if (isset($query['category'])) {
            $category = is_string($query['category']) ? Category::tryFrom($query['category']) : null;
            if ($category === null) {
                $errors['category'] = 'Filtre invalide : « Pro » ou « Perso ».';
            }
        }
        $status = null;
        if (isset($query['status'])) {
            $status = $this->parseStatus($query['status'], $legacy);
            if ($status === null) {
                $errors['status'] = $this->statusMessage($legacy);
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $tasks = $this->tasks->findAll($category, $status);
        $requirements = $this->tasks->requirementsFor(array_map(static fn(Task $t): int => (int) $t->id, $tasks));
        return $this->ok(200, [
            'data' => array_map(
                fn(Task $t): array => $this->present($t, $requirements[$t->id] ?? [], $legacy),
                $tasks,
            ),
        ]);
    }

    private function show(int $id, bool $legacy): array
    {
        $task = $this->tasks->find($id);
        return $task === null ? $this->notFound() : $this->ok(200, ['data' => $this->presentWithRequirements($task, $legacy)]);
    }

    /** @param array<string,mixed> $data */
    private function create(array $data, bool $legacy): array
    {
        return SchedulingPersistence::atomic(
            $this->tasks->pdo(),
            fn(): array => $this->createLocked($data, $legacy),
        );
    }

    /** @param array<string,mixed> $data */
    private function createLocked(array $data, bool $legacy): array
    {
        if (array_key_exists('status', $data)) {
            $status = $this->parseStatus($data['status'], $legacy);
            if ($status === null) {
                throw new ValidationException(['status' => $this->statusMessage($legacy)]);
            }
            $data['status'] = $status->value;
        }
        $task = Task::create($this->withProjectCategory($data));
        $requiredIds = $this->requiredIds($data);

        $task = $this->tasks->insert($task, $requiredIds);
        $next = $task->status === Status::Done ? $task->nextOccurrence() : null;
        $next = $next === null ? null : $this->tasks->insert($next);
        $body = ['data' => $this->presentWithRequirements($task, $legacy)];
        if ($next !== null) {
            $body['next_occurrence'] = $this->presentWithRequirements($next, $legacy);
        }
        $response = $this->ok(201, $body);
        $response['headers']['Location'] = ($legacy ? '/api/tasks/' : '/api/v1/tasks/') . $task->id;
        return $response;
    }

    /**
     * PUT remplace tous les champs (ceux omis sont effacés) ; PATCH ne modifie que ceux fournis.
     * Dans les deux cas, `status` déclenche une transition et `requirements` (si présent) remplace les prérequis.
     *
     * @param array<string,mixed> $data
     */
    private function update(int $id, array $data, bool $replace, bool $legacy): array
    {
        return SchedulingPersistence::atomic(
            $this->tasks->pdo(),
            fn(): array => $this->updateLocked($id, $data, $replace, $legacy),
        );
    }

    /** @param array<string,mixed> $data */
    private function updateLocked(int $id, array $data, bool $replace, bool $legacy): array
    {
        $task = $this->tasks->find($id);
        if ($task === null) {
            return $this->notFound();
        }

        $fields = ['title', 'category', 'importance', 'due_date', 'recurrence', 'duration_minutes', 'description', 'project', 'conclusions', 'scheduled_start', 'scheduled_end'];
        $changes = array_intersect_key($data, array_flip($fields));
        if ($replace) {
            $changes += array_fill_keys($fields, null);
        }
        $target = null;
        if (array_key_exists('status', $data)) {
            $target = $this->parseStatus($data['status'], $legacy);
            if ($target === null) {
                throw new ValidationException(['status' => $this->statusMessage($legacy)]);
            }
            $changes['status'] = $target->value;
        }
        $updated = $task->with($this->withProjectCategory($changes, $task->project));
        $requiredIds = $this->requiredIds($data);

        $next = $target === Status::Terminee && $target !== $task->status ? $updated->nextOccurrence() : null;

        $this->tasks->updateWithRequirements($updated, $requiredIds);
        $next = $next === null ? null : $this->tasks->insert($next);

        $body = ['data' => $this->presentWithRequirements($updated, $legacy)];
        if ($next !== null) {
            $body['next_occurrence'] = $this->presentWithRequirements($next, $legacy);
        }
        return $this->ok(200, $body);
    }

    private function delete(int $id): array
    {
        if (!$this->tasks->delete($id)) {
            return $this->notFound();
        }
        return ['status' => 204, 'headers' => [], 'body' => null];
    }

    /**
     * @param array<string,mixed> $data
     * @return list<int>|null null si `requirements` est absent
     * @throws ValidationException
     */
    private function requiredIds(array $data): ?array
    {
        if (!array_key_exists('requirements', $data)) {
            return null;
        }
        $raw = $data['requirements'];
        $message = 'Les prérequis doivent être une liste d\'identifiants de tâches.';
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ValidationException(['requirements' => $message]);
        }
        foreach ($raw as $value) {
            if (!is_int($value) || $value < 1) {
                throw new ValidationException(['requirements' => $message]);
            }
        }
        $ids = array_values(array_unique($raw));
        $missing = array_diff($ids, $this->tasks->existingIds($ids));
        if ($missing !== []) {
            throw new ValidationException(['requirements' => 'Tâches inexistantes : ' . implode(', ', $missing) . '.']);
        }
        return $ids;
    }

    /**
     * La catégorie d'une tâche rattachée à un projet est celle du projet : elle est déduite si absente
     * et refusée si elle la contredit. Le projet doit exister dans la liste des projets.
     *
     * @param array<string,mixed> $data
     * @param ?string $current projet actuel de la tâche (mise à jour partielle)
     * @return array<string,mixed>
     * @throws ValidationException
     */
    private function withProjectCategory(array $data, ?string $current = null): array
    {
        $name = array_key_exists('project', $data) ? $data['project'] : $current;
        if (!is_string($name) || trim($name) === '') {
            return $data;
        }
        $name = trim($name);
        $project = $this->projects->findByName($name);
        if ($project === null) {
            throw new ValidationException(['project' => "Projet inconnu : « $name ». Ajoutez-le d'abord à la liste des projets."]);
        }
        $given = $data['category'] ?? null;
        if ($given !== null && $given !== '' && $given !== $project->category->value) {
            throw new ValidationException(['category' => 'La catégorie est imposée par le projet : « ' . $project->category->value . ' ».']);
        }
        $data['project'] = $name;
        $data['category'] = $project->category->value;
        return $data;
    }

    /** @return array<string,mixed> */
    private function decode(string $rawBody): array
    {
        try {
            $data = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestException('Le corps de la requête doit être du JSON valide.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new BadRequestException('Le corps de la requête doit être un objet JSON.');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function presentWithRequirements(Task $task, bool $legacy): array
    {
        return $this->present($task, $this->tasks->requirementsFor([(int) $task->id])[$task->id] ?? [], $legacy);
    }

    /**
     * @param list<array{id:int,title:string,status:string}> $requirements
     * @return array<string,mixed>
     */
    private function present(Task $task, array $requirements, bool $legacy): array
    {
        $data = $task->toArray();
        if ($legacy) {
            $data['status'] = $this->legacyStatus($data['status']);
            foreach ($requirements as &$requirement) {
                $requirement['status'] = $this->legacyStatus($requirement['status']);
            }
            unset($requirement);
        }
        return $data + ['requirements' => $requirements];
    }

    private function legacyStatus(string $status): string
    {
        return match ($status) {
            'todo' => 'a_faire',
            'in_progress' => 'en_cours',
            'done' => 'terminee',
            default => $status,
        };
    }

    private function parseStatus(mixed $value, bool $legacy): ?Status
    {
        if (!is_string($value)) {
            return null;
        }
        if ($legacy) {
            $value = match ($value) {
                'a_faire' => 'todo',
                'en_cours' => 'in_progress',
                'terminee' => 'done',
                'scheduled' => 'scheduled',
                default => '',
            };
        }
        return Status::tryFrom($value);
    }

    private function statusMessage(bool $legacy): string
    {
        return $legacy
            ? 'Le statut doit être : a_faire, scheduled, en_cours ou terminee.'
            : 'Le statut doit être : todo, scheduled, in_progress ou done.';
    }

    /** @param array<string,mixed> $body */
    private function ok(int $status, array $body): array
    {
        return ['status' => $status, 'headers' => [], 'body' => $body];
    }

    /** @param array<string,mixed> $details */
    private function error(int $status, string $code, string $message, array $details = []): array
    {
        $error = ['code' => $code, 'message' => $message] + ($details ? ['details' => $details] : []);
        return ['status' => $status, 'headers' => [], 'body' => ['error' => $error]];
    }

    private function notFound(): array
    {
        return $this->error(404, 'not_found', 'Tâche introuvable.');
    }

    /** @param list<string> $allowed */
    private function methodNotAllowed(array $allowed): array
    {
        $response = $this->error(405, 'method_not_allowed', 'Méthode non autorisée.');
        $response['headers']['Allow'] = implode(', ', $allowed);
        return $response;
    }
}
