<?php

declare(strict_types=1);

namespace App\Api;

use App\Agenda\AgendaRepository;
use App\Agenda\ReservedSlot;
use App\Task\Category;

final class AgendaApi
{
    public function __construct(private readonly AgendaRepository $agenda)
    {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{status:int,headers:array<string,string>,body:?array<string,mixed>}
     */
    public function handle(string $method, string $path, array $query = [], string $rawBody = ''): array
    {
        if (rtrim($path, '/') !== '/api/v1/agenda') {
            return $this->error(404, 'not_found', 'Ressource inconnue.');
        }
        if (strtoupper($method) !== 'GET') {
            return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => [
                'error' => ['code' => 'method_not_allowed', 'message' => 'Méthode non autorisée.'],
            ]];
        }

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
        } elseif ($start !== null && $end->getTimestamp() - $start->getTimestamp() > AgendaRepository::MAX_PERIOD_DAYS * 86400) {
            $errors['end'] = 'La période ne peut pas dépasser ' . AgendaRepository::MAX_PERIOD_DAYS . ' jours.';
        }
        $category = null;
        if (array_key_exists('category', $query)) {
            $category = is_string($query['category']) ? Category::tryFrom($query['category']) : null;
            if ($category === null) {
                $errors['category'] = 'Filtre invalide : « Pro » ou « Perso ».';
            }
        }
        if ($errors !== []) {
            return $this->error(422, 'validation_failed', 'Données invalides.', $errors);
        }

        try {
            return [
                'status' => 200,
                'headers' => [],
                'body' => [
                    'data' => $this->agenda->findAll($start, $end, $category),
                    'limit_days' => AgendaRepository::MAX_PERIOD_DAYS,
                ],
            ];
        } catch (\InvalidArgumentException $e) {
            return $this->error(422, 'validation_failed', 'Données invalides.', ['period' => $e->getMessage()]);
        }
    }

    /** @param array<string,mixed> $details */
    private function error(int $status, string $code, string $message, array $details = []): array
    {
        return ['status' => $status, 'headers' => [], 'body' => [
            'error' => ['code' => $code, 'message' => $message] + ($details === [] ? [] : ['details' => $details]),
        ]];
    }
}
