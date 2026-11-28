<?php

declare(strict_types=1);

namespace App\Api;

use App\Agenda\ReservedSlot;
use App\Agenda\ReservedSlotNotFoundException;
use App\Agenda\ReservedSlotRepository;
use App\Agenda\ReservedSlotValidationException;
use App\Task\Category;
use JsonException;

/** API REST JSON des créneaux réservés (`/api/v1/reserved-slots`). */
final class ReservedSlotApi
{
    public const BATCH_LIMIT = 100;

    public function __construct(private readonly ReservedSlotRepository $slots)
    {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{status:int,headers:array<string,string>,body:?array<string,mixed>}
     */
    public function handle(string $method, string $path, array $query = [], string $rawBody = ''): array
    {
        if (!preg_match('#^/api/v1/reserved-slots(?:/batch|/([^/]+)/([^/]+))?/?$#', $path, $matches)) {
            return $this->error(404, 'not_found', 'Ressource inconnue.');
        }

        $batch = str_ends_with(rtrim($path, '/'), '/batch');
        $categorySegment = $matches[1] ?? null;
        $externalIdSegment = $matches[2] ?? null;
        try {
            $method = strtoupper($method);
            if ($batch) {
                return $method === 'POST'
                    ? $this->batch($this->decode($rawBody))
                    : $this->methodNotAllowed(['POST']);
            }
            if ($categorySegment !== null && $externalIdSegment !== null) {
                $category = Category::tryFrom(rawurldecode($categorySegment));
                $externalId = rawurldecode($externalIdSegment);
                if ($category === null || $externalId === '') {
                    return $this->notFound();
                }
                return match ($method) {
                    'PUT' => $this->upsert($this->withPathKey($this->decode($rawBody), $category, $externalId)),
                    'DELETE' => $this->delete($category, $externalId),
                    default => $this->methodNotAllowed(['PUT', 'DELETE']),
                };
            }
            return match ($method) {
                'GET' => $this->list($query),
                'POST' => $this->upsert($this->decode($rawBody)),
                default => $this->methodNotAllowed(['GET', 'POST']),
            };
        } catch (BadRequestException $e) {
            return $this->error(400, 'bad_request', $e->getMessage());
        } catch (ReservedSlotValidationException $e) {
            return $this->error(422, 'validation_failed', 'Données invalides.', $e->errors);
        } catch (ReservedSlotNotFoundException $e) {
            return $this->error(404, 'not_found', $e->getMessage());
        }
    }

    /** @param array<string,mixed> $data */
    private function upsert(array $data): array
    {
        $slot = ReservedSlot::create($data);
        $created = !$this->slots->exists($slot->category, $slot->externalId);
        $saved = $this->slots->upsert($slot);
        $body = [
            'data' => $saved->toArray(),
            'outcome' => $created ? 'created' : 'updated',
            'conflicts' => $this->slots->findConflictingScheduledTasks($saved),
        ];
        $response = $this->ok($created ? 201 : 200, $body);
        if ($created) {
            $response['headers']['Location'] = $this->location($saved->category, $saved->externalId);
        }
        return $response;
    }

    /** @param array<string,mixed> $data */
    private function batch(array $data): array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new ReservedSlotValidationException(['items' => 'Le lot doit contenir une liste « items ».']);
        }
        if (count($items) > self::BATCH_LIMIT) {
            throw new ReservedSlotValidationException(['items' => 'La taille maximale du lot est de ' . self::BATCH_LIMIT . ' éléments.']);
        }

        $results = [];
        foreach ($items as $index => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                $results[] = [
                    'index' => $index,
                    'status' => 'rejected',
                    'error' => ['code' => 'validation_failed', 'message' => 'Chaque élément doit être un objet JSON.'],
                ];
                continue;
            }
            try {
                $slot = ReservedSlot::create($item);
                $created = !$this->slots->exists($slot->category, $slot->externalId);
                $saved = $this->slots->upsert($slot);
                $results[] = [
                    'index' => $index,
                    'status' => $created ? 'created' : 'updated',
                    'data' => $saved->toArray(),
                    'conflicts' => $this->slots->findConflictingScheduledTasks($saved),
                ];
            } catch (ReservedSlotValidationException $e) {
                $results[] = [
                    'index' => $index,
                    'status' => 'rejected',
                    'error' => ['code' => 'validation_failed', 'message' => 'Données invalides.', 'details' => $e->errors],
                ];
            }
        }
        return $this->ok(200, ['data' => $results, 'limit' => self::BATCH_LIMIT]);
    }

    /** @param array<string,mixed> $query */
    private function list(array $query): array
    {
        $errors = [];
        $start = ReservedSlot::parseInstant($query['start'] ?? null);
        if ($start === null) {
            $errors['start'] = 'Le début doit être un instant RFC 3339 valide avec fuseau et précision à la seconde.';
        }
        $end = ReservedSlot::parseInstant($query['end'] ?? null);
        if ($end === null) {
            $errors['end'] = 'La fin doit être un instant RFC 3339 valide avec fuseau et précision à la seconde.';
        } elseif ($start !== null && $end <= $start) {
            $errors['end'] = 'La fin de période doit être postérieure au début.';
        }
        $category = null;
        if (array_key_exists('category', $query)) {
            $category = is_string($query['category']) ? Category::tryFrom($query['category']) : null;
            if ($category === null) {
                $errors['category'] = 'Filtre invalide : « Pro » ou « Perso ».';
            }
        }
        if ($errors !== []) {
            throw new ReservedSlotValidationException($errors);
        }

        $slots = $this->slots->findAll($start, $end, $category);
        return $this->ok(200, ['data' => array_map(static fn(ReservedSlot $slot): array => $slot->toArray(), $slots)]);
    }

    private function delete(Category $category, string $externalId): array
    {
        $this->slots->delete($category, $externalId);
        return ['status' => 204, 'headers' => [], 'body' => null];
    }

    /** @param array<string,mixed> $data
     *  @return array<string,mixed>
     */
    private function withPathKey(array $data, Category $category, string $externalId): array
    {
        if (isset($data['category']) && $data['category'] !== $category->value) {
            throw new ReservedSlotValidationException(['category' => 'La catégorie ne correspond pas au chemin.']);
        }
        if (isset($data['external_id']) && $data['external_id'] !== $externalId) {
            throw new ReservedSlotValidationException(['external_id' => 'L’identifiant externe ne correspond pas au chemin.']);
        }
        return $data + ['category' => $category->value, 'external_id' => $externalId];
    }

    /** @return array<string,mixed> */
    private function decode(string $rawBody): array
    {
        try {
            $data = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestException('Le corps de la requête doit être du JSON valide.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new BadRequestException('Le corps de la requête doit être un objet JSON.');
        }
        return $data;
    }

    private function location(Category $category, string $externalId): string
    {
        return '/api/v1/reserved-slots/' . rawurlencode($category->value) . '/' . rawurlencode($externalId);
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
        return $this->error(404, 'not_found', 'Créneau réservé introuvable.');
    }

    /** @param list<string> $allowed */
    private function methodNotAllowed(array $allowed): array
    {
        $response = $this->error(405, 'method_not_allowed', 'Méthode non autorisée.');
        $response['headers']['Allow'] = implode(', ', $allowed);
        return $response;
    }
}
