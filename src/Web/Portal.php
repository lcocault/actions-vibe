<?php

declare(strict_types=1);

namespace App\Web;

use App\Api\ProjectApi;
use App\Api\TaskApi;
use App\Agenda\AgendaRepository;
use App\Auth;
use App\Task\Category;
use App\Task\Eisenhower;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Portail web : pages HTML rendues côté serveur, s'appuyant sur `TaskApi` en mémoire
 * (mêmes règles de validation, transitions, périodicité et dépendances que l'API REST).
 * Indépendant de la SAPI : `handle()` retourne la réponse, `public/index.php` l'émet.
 */
final class Portal
{
    private const FIELDS = ['title', 'category', 'importance', 'due_date', 'recurrence', 'duration_minutes', 'description', 'project', 'conclusions'];
    private string $currentUrl = '/';

    public function __construct(
        private readonly TaskApi $api,
        private readonly ProjectApi $projectApi,
        private readonly Session $session,
        private readonly AgendaRepository $agenda,
        private readonly ?Auth $auth = null,
        private readonly ?DateTimeImmutable $currentTime = null,
    )
    {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public function handle(string $method, string $path, array $query = [], array $post = []): array
    {
        $method = strtoupper($method);
        $path = rtrim($path, '/') ?: '/';
        $this->currentUrl = $path . ($query === [] ? '' : '?' . http_build_query($query));

        if ($path === '/theme') {
            if ($method !== 'POST') {
                return $this->notAllowed();
            }
            if (!$this->session->checkCsrf($post['_csrf'] ?? null)) {
                return $this->page(403, 'Requête refusée', 'error', ['message' => 'Jeton CSRF invalide ou expiré. Rechargez la page et réessayez.']);
            }
            $theme = $post['theme'] ?? null;
            if (!is_string($theme) || !in_array($theme, ['auto', 'light', 'dark'], true)) {
                return $this->page(400, 'Requête invalide', 'error', ['message' => 'Thème invalide.']);
            }
            $back = $post['back'] ?? '/';
            if (!is_string($back) || !preg_match('#^/(?!/)[^\x00-\x20\x7f\\\\]*$#D', $back)) {
                $back = '/';
            }
            $response = $this->redirect($back);
            $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? '; Secure' : '';
            $response['headers']['Set-Cookie'] = 'theme=' . $theme . '; Max-Age=31536000; Path=/; HttpOnly; SameSite=Lax' . $secure;
            return $response;
        }

        if ($path === '/login') {
            if ($method === 'GET') {
                return $this->loginPage();
            }
            if ($method === 'POST' && !$this->session->checkCsrf($post['_csrf'] ?? null)) {
                return $this->page(403, 'Requête refusée', 'error', ['message' => 'Jeton CSRF invalide ou expiré. Rechargez la page et réessayez.']);
            }
            return $method === 'POST' ? $this->login($post) : $this->notAllowed();
        }

        if ($this->auth !== null && !$this->session->authenticated()) {
            return $this->redirect('/login');
        }

        if ($method === 'POST' && !$this->session->checkCsrf($post['_csrf'] ?? null)) {
            return $this->page(403, 'Requête refusée', 'error', ['message' => 'Jeton CSRF invalide ou expiré. Rechargez la page et réessayez.']);
        }

        if ($path === '/logout') {
            return $method === 'POST' ? $this->logout() : $this->notAllowed();
        }

        if ($path === '/') {
            return $method === 'GET' ? $this->index($query) : $this->notAllowed();
        }
        if ($path === '/matrix') {
            return $method === 'GET' ? $this->globalMatrix($query) : $this->notAllowed();
        }
        if ($path === '/agenda') {
            return $method === 'GET' ? $this->agenda($query) : $this->notAllowed();
        }
        if ($path === '/tasks/new') {
            return $method === 'GET' ? $this->form(null, [], []) : $this->notAllowed();
        }
        if ($path === '/tasks') {
            return $method === 'POST' ? $this->save(null, $post) : $this->notAllowed();
        }
        if ($path === '/projects') {
            return match ($method) {
                'GET' => $this->projects(),
                'POST' => $this->saveProject(null, $post),
                default => $this->notAllowed(),
            };
        }
        if ($path === '/projects/new') {
            return $method === 'GET' ? $this->projectForm(null, [], []) : $this->notAllowed();
        }
        if (preg_match('#^/projects/(\d+)(?:/(edit|delete))?$#', $path, $m)) {
            $id = (int) $m[1];
            return match ([$method, $m[2] ?? '']) {
                ['GET', ''] => $this->showProject($id, $query),
                ['GET', 'edit'] => $this->editProject($id),
                ['POST', ''] => $this->saveProject($id, $post),
                ['POST', 'delete'] => $this->deleteProject($id),
                default => $this->notAllowed(),
            };
        }
        if (preg_match('#^/tasks/(\d+)(?:/(edit|status|schedule|delete))?$#', $path, $m)) {
            $id = (int) $m[1];
            return match ([$method, $m[2] ?? '']) {
                ['GET', ''] => $this->show($id),
                ['GET', 'edit'] => $this->edit($id),
                ['POST', ''] => $this->save($id, $post),
                ['POST', 'status'] => $this->changeStatus($id, $post),
                ['POST', 'schedule'] => $this->schedule($id, $post),
                ['POST', 'delete'] => $this->delete($id),
                default => $this->notAllowed(),
            };
        }
        return $this->page(404, 'Page introuvable', 'error', ['message' => 'Cette page n\'existe pas.']);
    }

    private function loginPage(): array
    {
        return $this->page(200, 'Connexion', 'login', ['loginError' => null]);
    }

    /** @param array<string,mixed> $post */
    private function login(array $post): array
    {
        $identity = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        if ($this->auth === null || !$this->auth->canAttempt($identity) || !$this->auth->passwordMatches($password)) {
            $this->auth?->recordFailure($identity);
            return $this->page(401, 'Connexion', 'login', ['loginError' => 'Identifiants invalides.']);
        }
        $this->auth->clearFailures($identity);
        $this->session->login();
        return $this->redirect('/');
    }

    private function logout(): array
    {
        $this->session->logout();
        return $this->redirect('/login');
    }

    /** @param array<string,mixed> $query */
    private function index(array $query): array
    {
        $filters = [];
        foreach (['category', 'status'] as $key) {
            if (isset($query[$key]) && is_string($query[$key]) && $query[$key] !== '') {
                $filters[$key] = $query[$key];
            }
        }
        $showAll = ($filters['status'] ?? null) === 'all';
        $apiFilters = $filters;
        if ($showAll) {
            unset($apiFilters['status']);
        }
        $r = $this->api->handle('GET', '/api/tasks', $apiFilters);
        if ($r['status'] !== 200) {
            $filters = [];
            $apiFilters = [];
            $showAll = false;
            $r = $this->api->handle('GET', '/api/tasks', $apiFilters);
        }
        $tasks = $r['body']['data'] ?? [];
        if (!$showAll && !isset($apiFilters['status'])) {
            $tasks = array_values(array_filter(
                $tasks,
                static fn(array $task): bool => $task['status'] !== 'terminee',
            ));
        }
        return $this->page(200, 'Actions', 'list', ['tasks' => $tasks, 'filters' => $filters]);
    }

    /** @param array<string,mixed> $query */
    private function globalMatrix(array $query): array
    {
        $tasks = $this->api->handle('GET', '/api/tasks')['body']['data'] ?? [];
        $matrix = Eisenhower::matrix($tasks, new \DateTimeImmutable('today'));
        $importance = is_string($query['importance'] ?? null) ? $query['importance'] : '';
        $urgency = is_string($query['urgency'] ?? null) ? $query['urgency'] : '';
        $selection = isset($matrix[$importance][$urgency])
            ? ['importance' => $importance, 'urgency' => $urgency, 'tasks' => $matrix[$importance][$urgency]]
            : null;
        return $this->page(200, 'Matrice globale', 'matrix', [
            'matrix' => $matrix,
            'selection' => $selection,
        ]);
    }

    /** @param array<string,mixed> $query */
    private function agenda(array $query): array
    {
        $zone = new DateTimeZone('Europe/Paris');
        $category = null;
        if (array_key_exists('categorie', $query)) {
            $rawCategory = $query['categorie'] ?? null;
            $category = $rawCategory === '' ? null : (is_string($rawCategory) ? Category::tryFrom($rawCategory) : null);
            if ($rawCategory !== '' && $category === null) {
                return $this->page(422, 'Agenda', 'error', ['message' => 'La catégorie doit être « Pro » ou « Perso ».']);
            }
        }
        $week = is_string($query['semaine'] ?? null) && preg_match('/^\d{4}-W(?:0[1-9]|[1-4]\d|5[0-3])$/D', $query['semaine'])
            ? $query['semaine']
            : (new DateTimeImmutable('now', $zone))->format('o-\WW');
        $year = (int) substr($week, 0, 4);
        $weekNumber = (int) substr($week, 6, 2);
        $monday = (new DateTimeImmutable("$year-01-04", $zone))
            ->modify('monday this week')
            ->modify('+' . (($weekNumber - 1) * 7) . ' days');
        if ($monday->format('o-\WW') !== $week) {
            $week = (new DateTimeImmutable('now', $zone))->format('o-\WW');
            $year = (int) substr($week, 0, 4);
            $weekNumber = (int) substr($week, 6, 2);
            $monday = (new DateTimeImmutable("$year-01-04", $zone))
                ->modify('monday this week')
                ->modify('+' . (($weekNumber - 1) * 7) . ' days');
        }
        $nextMonday = $monday->modify('+7 days');
        $previousWeek = $monday->modify('-7 days')->format('o-\WW');
        $nextWeek = $nextMonday->format('o-\WW');
        $periodStart = $monday->setTimezone(new DateTimeZone('UTC'));
        $periodEnd = $nextMonday->setTimezone(new DateTimeZone('UTC'));

        $now = new DateTimeImmutable('now', $zone);
        $items = $this->agenda->findAll($periodStart, $periodEnd, $category, $now);
        $days = $this->buildAgendaDays($items, $monday, $now, $zone);

        return $this->page(200, 'Agenda — semaine ' . $week, 'agenda', [
            'week' => $week,
            'previousWeek' => $previousWeek,
            'nextWeek' => $nextWeek,
            'todayWeek' => (new DateTimeImmutable('now', $zone))->format('o-\WW'),
            'category' => $category?->value,
            'days' => $days,
            'timeLabels' => range(7, 20),
            'hasItems' => $items !== [],
        ]);
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function buildAgendaDays(array $items, DateTimeImmutable $monday, DateTimeImmutable $now, DateTimeZone $zone): array
    {
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $dayStart = $monday->modify("+$i days");
            $dayEnd = $dayStart->modify('+1 day');
            $visibleStart = $dayStart->setTime(7, 0);
            $visibleEnd = $dayStart->setTime(21, 0);
            $beforeItems = [];
            $afterItems = [];
            $gridItems = [];

            foreach ($items as $item) {
                $itemStart = (new DateTimeImmutable($item['starts_at']))->setTimezone($zone);
                $itemEnd = (new DateTimeImmutable($item['ends_at']))->setTimezone($zone);
                if ($itemStart >= $dayEnd || $itemEnd <= $dayStart) {
                    continue;
                }

                $segmentStart = $itemStart < $dayStart ? $dayStart : $itemStart;
                $segmentEnd = $itemEnd > $dayEnd ? $dayEnd : $itemEnd;
                $entry = [
                    'item' => $item,
                    'start' => $segmentStart,
                    'end' => $segmentEnd,
                    'continuesBeforeDay' => $itemStart < $dayStart,
                    'continuesAfterDay' => $itemEnd > $dayEnd,
                ];
                $displayStart = $segmentStart < $visibleStart ? $visibleStart : $segmentStart;
                $displayEnd = $segmentEnd > $visibleEnd ? $visibleEnd : $segmentEnd;

                if ($segmentEnd <= $visibleStart) {
                    $entry['offHours'] = 'before';
                    $beforeItems[] = $entry;
                } elseif ($segmentStart >= $visibleEnd) {
                    $entry['offHours'] = 'after';
                    $afterItems[] = $entry;
                } else {
                    $startSeconds = $displayStart->getTimestamp() - $visibleStart->getTimestamp();
                    $endSeconds = $displayEnd->getTimestamp() - $visibleStart->getTimestamp();
                    $entry['continuesBeforeHours'] = $segmentStart < $visibleStart;
                    $entry['continuesAfterHours'] = $segmentEnd > $visibleEnd;
                    $entry['gridStart'] = max(1, intdiv($startSeconds, 60) + 1);
                    $entry['gridEnd'] = min(841, intdiv($endSeconds + 59, 60) + 1);
                    $entry['laneEnd'] = $displayEnd->getTimestamp();
                    $entry['laneStart'] = $displayStart->getTimestamp();
                    $gridItems[] = $entry;
                }
            }

            usort($gridItems, static fn(array $a, array $b): int => $a['laneStart'] <=> $b['laneStart']
                ?: $a['laneEnd'] <=> $b['laneEnd']);
            $activeLanes = [];
            $laneCount = 1;
            foreach ($gridItems as &$entry) {
                foreach ($activeLanes as $lane => $end) {
                    if ($end <= $entry['laneStart']) {
                        unset($activeLanes[$lane]);
                    }
                }
                $lane = 0;
                while (isset($activeLanes[$lane])) {
                    $lane++;
                }
                $entry['lane'] = $lane;
                $activeLanes[$lane] = $entry['laneEnd'];
                $laneCount = max($laneCount, count($activeLanes));
            }
            unset($entry);

            $currentMinute = null;
            if ($now->format('Y-m-d') === $dayStart->format('Y-m-d') && $now >= $visibleStart && $now <= $visibleEnd) {
                $currentMinute = intdiv($now->getTimestamp() - $visibleStart->getTimestamp(), 60);
            }
            $days[] = [
                'date' => $dayStart,
                'beforeItems' => $beforeItems,
                'items' => $gridItems,
                'afterItems' => $afterItems,
                'laneCount' => $laneCount,
                'currentMinute' => $currentMinute,
            ];
        }

        return $days;
    }

    private function show(int $id): array
    {
        $task = $this->load($id);
        return $task === null ? $this->missing() : $this->page(200, $task['title'], 'show', [
            'task' => $task,
            'scheduleValues' => $this->scheduleDefaults($task),
        ]);
    }

    private function edit(int $id): array
    {
        $task = $this->load($id);
        return $task === null ? $this->missing() : $this->form($task, $task, []);
    }

    /** @param array<string,mixed> $post */
    private function save(?int $id, array $post): array
    {
        $body = array_intersect_key($post, array_flip(self::FIELDS));
        foreach ($body as $key => $value) {
            $body[$key] = is_string($value) ? trim($value) : $value;
            if ($body[$key] === '') {
                $body[$key] = null;
            }
        }
        if (isset($body['project'])) {
            unset($body['category']); // la catégorie est celle du projet
        }
        $requirements = $post['requirements'] ?? [];
        $body['requirements'] = is_array($requirements)
            ? array_map('intval', array_values(array_filter($requirements, 'ctype_digit')))
            : [];
        if (isset($body['duration_minutes']) && ctype_digit((string) $body['duration_minutes'])) {
            $body['duration_minutes'] = (int) $body['duration_minutes'];
        }

        $r = $id === null ? $this->call('POST', '/api/tasks', $body) : $this->call('PATCH', "/api/tasks/$id", $body);
        if ($r['status'] === 404) {
            return $this->missing();
        }
        if ($r['status'] >= 400) {
            return $this->form($id === null ? null : $this->load($id), $post + ['requirements' => $body['requirements']], $this->errors($r));
        }
        $this->session->flash($id === null ? 'Tâche créée.' : 'Tâche modifiée.');
        return $this->redirect('/tasks/' . $r['body']['data']['id']);
    }

    /** @param array<string,mixed> $post */
    private function changeStatus(int $id, array $post): array
    {
        $r = $this->call('PATCH', "/api/tasks/$id", ['status' => $post['status'] ?? null]);
        if ($r['status'] === 404) {
            return $this->missing();
        }
        if ($r['status'] >= 400) {
            $this->session->flash(implode(' ', $this->errors($r)), 'error');
        } else {
            if (isset($r['body']['next_occurrence'])) {
                $next = $r['body']['next_occurrence'];
                $this->session->flash(
                    'Statut mis à jour. Prochaine occurrence créée : <a href="/tasks/' . (int) $next['id'] . '">'
                    . View::h($next['title']) . '</a>.',
                    'ok',
                    true,
                );
            } else {
                $this->session->flash('Statut mis à jour.');
            }
        }
        $back = $post['back'] ?? '';
        return $this->redirect($back === 'list' ? '/' : "/tasks/$id");
    }

    /** @param array<string,mixed> $post */
    private function schedule(int $id, array $post): array
    {
        $start = $post['scheduled_start'] ?? '';
        $end = $post['scheduled_end'] ?? '';
        $values = [
            'scheduled_start' => is_string($start) ? $start : '',
            'scheduled_end' => is_string($end) ? $end : '',
        ];
        $localErrors = [];
        foreach (['scheduled_start' => $start, 'scheduled_end' => $end] as $field => $value) {
            $error = $this->localScheduleError($value);
            if ($error !== null) {
                $localErrors[$field] = $error;
            }
        }
        if ($localErrors !== []) {
            $task = $this->load($id);
            return $task === null
                ? $this->missing()
                : $this->page(422, $task['title'], 'show', [
                    'task' => $task,
                    'scheduleErrors' => $localErrors,
                    'scheduleValues' => $values,
                ]);
        }
        $r = $this->call('PATCH', "/api/tasks/$id", [
            'status' => 'scheduled',
            'scheduled_start' => $this->scheduleInstant($start),
            'scheduled_end' => $this->scheduleInstant($end),
        ]);
        if ($r['status'] === 404) {
            return $this->missing();
        }
        if ($r['status'] >= 400) {
            $task = $this->load($id);
            return $task === null
                ? $this->missing()
                : $this->page(422, $task['title'], 'show', [
                    'task' => $task,
                    'scheduleErrors' => $this->errors($r),
                    'scheduleValues' => $values,
                ]);
        }
        $this->session->flash('Tâche planifiée.');
        return $this->redirect("/tasks/$id");
    }

    private function scheduleInstant(mixed $value): mixed
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            return $value;
        }
        $local = strlen($value) === 16 ? $value . ':00' : $value;
        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s',
            $local,
            new \DateTimeZone('Europe/Paris'),
        );
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i:s') !== $local) {
            return $value;
        }
        return $date->format('Y-m-d\TH:i:sP');
    }

    /** @param array<string,mixed> $task @return array{scheduled_start:string,scheduled_end:string} */
    private function scheduleDefaults(array $task): array
    {
        $zone = new DateTimeZone('Europe/Paris');
        $start = isset($task['scheduled_start']) && $task['scheduled_start'] !== null
            ? (new DateTimeImmutable((string) $task['scheduled_start'], new DateTimeZone('UTC')))->setTimezone($zone)
            : ($this->currentTime ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        if ($task['scheduled_start'] === null) {
            $minutes = (int) $start->format('i');
            $start = $start->setTime((int) $start->format('H'), $minutes, 0)
                ->modify('+' . (15 - ($minutes % 15)) . ' minutes');
        }
        $end = isset($task['scheduled_end']) && $task['scheduled_end'] !== null
            ? (new DateTimeImmutable((string) $task['scheduled_end'], new DateTimeZone('UTC')))->setTimezone($zone)
            : $start->modify('+' . max(1, (int) ($task['duration_minutes'] ?? 0) ?: 60) . ' minutes');
        return [
            'scheduled_start' => $start->format('Y-m-d\TH:i:s'),
            'scheduled_end' => $end->format('Y-m-d\TH:i:s'),
        ];
    }

    private function localScheduleError(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            return null;
        }
        $local = strlen($value) === 16 ? $value . ':00' : $value;
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $local, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($naive === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $naive->format('Y-m-d\TH:i:s') !== $local) {
            return null;
        }
        $zone = new DateTimeZone('Europe/Paris');
        $offsets = [];
        foreach ($zone->getTransitions($naive->getTimestamp() - 172800, $naive->getTimestamp() + 172800) as $transition) {
            $offsets[(int) $transition['offset']] = true;
        }
        $matches = [];
        foreach (array_keys($offsets) as $offset) {
            $candidate = $naive->modify(sprintf('%+d seconds', -$offset))->setTimezone($zone);
            if ($candidate->format('Y-m-d\TH:i:s') === $local) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) === 0) {
            return 'Cette heure n’existe pas en Europe/Paris lors du changement d’heure. Choisissez une autre heure.';
        }
        if (count($matches) > 1) {
            return 'Cette heure est ambiguë en Europe/Paris lors du changement d’heure. Choisissez une autre heure.';
        }
        return null;
    }

    private function delete(int $id): array
    {
        $r = $this->call('DELETE', "/api/tasks/$id");
        if ($r['status'] === 404) {
            return $this->missing();
        }
        $this->session->flash('Tâche supprimée.');
        return $this->redirect('/');
    }

    /**
     * @param ?array<string,mixed> $task tâche éditée (null en création)
     * @param array<string,mixed> $values
     * @param array<string,string> $errors
     */
    private function form(?array $task, array $values, array $errors): array
    {
        $r = $this->api->handle('GET', '/api/tasks');
        $candidates = array_values(array_filter(
            $r['body']['data'] ?? [],
            static fn(array $t): bool => $task === null || $t['id'] !== $task['id'],
        ));
        if (isset($values['requirements']) && is_array($values['requirements']) && $values['requirements'] !== []) {
            $first = reset($values['requirements']);
            if (is_array($first)) {
                $values['requirements'] = array_column($values['requirements'], 'id');
            }
        }
        return $this->page($errors === [] ? 200 : 422, $task === null ? 'Nouvelle tâche' : 'Modifier la tâche', 'form', [
            'task' => $task,
            'values' => $values,
            'errors' => $errors,
            'candidates' => $candidates,
            'projects' => $this->projectApi->handle('GET', '/api/projects')['body']['data'] ?? [],
        ]);
    }

    private function projects(): array
    {
        $r = $this->projectApi->handle('GET', '/api/projects');
        return $this->page(200, 'Projets', 'projects', ['projects' => $r['body']['data'] ?? []]);
    }

    /** @param array<string,mixed> $query */
    private function showProject(int $id, array $query = []): array
    {
        $project = $this->loadProject($id);
        if ($project === null) {
            return $this->missingProject();
        }
        $tasks = array_values(array_filter(
            $this->api->handle('GET', '/api/tasks')['body']['data'] ?? [],
            static fn(array $t): bool => $t['project'] === $project['name'],
        ));
        $summary = array_fill_keys(array_keys(View::STATUS_LABELS), 0);
        $blocked = 0;
        foreach ($tasks as $t) {
            $summary[$t['status']]++;
            $blocked += View::isBlocked($t) ? 1 : 0;
        }
        $matrix = Eisenhower::matrix($tasks, new \DateTimeImmutable('today'));
        $importance = is_string($query['importance'] ?? null) ? $query['importance'] : '';
        $urgency = is_string($query['urgency'] ?? null) ? $query['urgency'] : '';
        $selection = isset($matrix[$importance][$urgency])
            ? ['importance' => $importance, 'urgency' => $urgency, 'tasks' => $matrix[$importance][$urgency]]
            : null;
        return $this->page(200, $project['name'], 'project_show', [
            'project' => $project,
            'tasks' => $tasks,
            'summary' => $summary,
            'blocked' => $blocked,
            'matrix' => $matrix,
            'selection' => $selection,
        ]);
    }

    private function editProject(int $id): array
    {
        $project = $this->loadProject($id);
        return $project === null ? $this->missingProject() : $this->projectForm($project, $project, []);
    }

    /** @param array<string,mixed> $post */
    private function saveProject(?int $id, array $post): array
    {
        $body = [];
        foreach (['name', 'category'] as $key) {
            $body[$key] = is_string($post[$key] ?? null) ? trim($post[$key]) : null;
        }
        $r = $id === null
            ? $this->projectApi->handle('POST', '/api/projects', [], json_encode($body, JSON_THROW_ON_ERROR))
            : $this->projectApi->handle('PUT', "/api/projects/$id", [], json_encode($body, JSON_THROW_ON_ERROR));
        if ($r['status'] === 404) {
            return $this->missingProject();
        }
        if ($r['status'] >= 400) {
            return $this->projectForm($id === null ? null : $this->loadProject($id), $post, $this->errors($r));
        }
        $this->session->flash($id === null ? 'Projet créé.' : 'Projet modifié.');
        return $this->redirect('/projects');
    }

    private function deleteProject(int $id): array
    {
        $r = $this->projectApi->handle('DELETE', "/api/projects/$id");
        if ($r['status'] === 404) {
            return $this->missingProject();
        }
        if ($r['status'] >= 400) {
            $this->session->flash($r['body']['error']['message'] ?? 'Suppression impossible.', 'error');
        } else {
            $this->session->flash('Projet supprimé.');
        }
        return $this->redirect('/projects');
    }

    /**
     * @param ?array<string,mixed> $project projet édité (null en création)
     * @param array<string,mixed> $values
     * @param array<string,string> $errors
     */
    private function projectForm(?array $project, array $values, array $errors): array
    {
        return $this->page($errors === [] ? 200 : 422, $project === null ? 'Nouveau projet' : 'Modifier le projet', 'project_form', [
            'project' => $project,
            'values' => $values,
            'errors' => $errors,
        ]);
    }

    /** @return ?array<string,mixed> */
    private function loadProject(int $id): ?array
    {
        $r = $this->projectApi->handle('GET', "/api/projects/$id");
        return $r['status'] === 200 ? $r['body']['data'] : null;
    }

    private function missingProject(): array
    {
        return $this->page(404, 'Projet introuvable', 'error', ['message' => 'Ce projet n\'existe pas (ou plus).']);
    }

    /** @return ?array<string,mixed> */
    private function load(int $id): ?array
    {
        $r = $this->api->handle('GET', "/api/tasks/$id");
        return $r['status'] === 200 ? $r['body']['data'] : null;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{status:int,headers:array<string,string>,body:?array<string,mixed>}
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        return $this->api->handle($method, $path, [], $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array{status:int,body:?array<string,mixed>} $response
     * @return array<string,string>
     */
    private function errors(array $response): array
    {
        $error = $response['body']['error'] ?? [];
        $details = $error['details'] ?? [];
        if (($error['code'] ?? '') === 'dependency_cycle') {
            return ['requirements' => $error['message'] ?? 'Cycle de dépendances.'];
        }
        if (($error['code'] ?? '') === 'validation_failed' && $details !== []) {
            return $details;
        }
        return ['_' => $error['message'] ?? 'Erreur inattendue.'];
    }

    /**
     * @param array<string,mixed> $data
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function page(int $status, string $title, string $view, array $data = []): array
    {
        $theme = $_COOKIE['theme'] ?? 'auto';
        $data += [
            'csrf' => $this->session->csrfToken(), 'flashes' => $this->session->takeFlashes(),
            'theme' => is_string($theme) && in_array($theme, ['auto', 'light', 'dark'], true) ? $theme : 'auto',
            'currentUrl' => $this->currentUrl,
        ];
        return ['status' => $status, 'headers' => [], 'body' => View::render($view, $title, $data)];
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function redirect(string $to): array
    {
        return ['status' => 303, 'headers' => ['Location' => $to], 'body' => ''];
    }

    private function missing(): array
    {
        return $this->page(404, 'Tâche introuvable', 'error', ['message' => 'Cette tâche n\'existe pas (ou plus).']);
    }

    private function notAllowed(): array
    {
        return $this->page(405, 'Méthode non autorisée', 'error', ['message' => 'Méthode non autorisée.']);
    }
}
