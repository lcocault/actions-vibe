<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Api\AgendaApi;
use App\Api\ProjectApi;
use App\Api\ReservedSlotApi;
use App\Api\TaskApi;
use JsonException;

/**
 * Serveur MCP (transport « Streamable HTTP », JSON-RPC 2.0) exposant tâches, projets et créneaux réservés.
 * Indépendant de HTTP/SAPI, comme les API qu'il réutilise en mémoire : `handle()` reçoit la méthode
 * HTTP et le corps brut, et retourne `{status, headers, body}` (body = chaîne JSON ou null).
 */
final class McpServer
{
    private const SUPPORTED_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const PARSE_ERROR = -32700;
    private const INVALID_REQUEST = -32600;
    private const METHOD_NOT_FOUND = -32601;
    private const INVALID_PARAMS = -32602;

    public function __construct(
        private readonly TaskApi $api,
        private readonly ProjectApi $projectApi,
        private readonly ReservedSlotApi $reservedSlotApi,
        private readonly AgendaApi $agendaApi,
    ) {
    }

    /** @return array{status:int,headers:array<string,string>,body:?string} */
    public function handle(string $method, string $rawBody): array
    {
        $method = strtoupper($method);
        if ($method !== 'POST') {
            return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => null];
        }

        try {
            $message = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->json($this->failure(null, self::PARSE_ERROR, 'JSON invalide.'), 400);
        }
        if (!is_array($message) || $message === []) {
            return $this->json($this->failure(null, self::INVALID_REQUEST, 'Requête JSON-RPC invalide.'), 400);
        }

        if (array_is_list($message)) {
            $responses = [];
            foreach ($message as $item) {
                $response = $this->dispatch($item);
                if ($response !== null) {
                    $responses[] = $response;
                }
            }
            return $responses === [] ? $this->accepted() : $this->json($responses);
        }

        $response = $this->dispatch($message);
        return $response === null ? $this->accepted() : $this->json($response);
    }

    /** @return array<string,mixed>|null null pour une notification ou une réponse client (rien à répondre) */
    private function dispatch(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->failure(null, self::INVALID_REQUEST, 'Requête JSON-RPC invalide.');
        }
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        if ($hasId && !is_int($id) && !is_string($id)) {
            return $this->failure(null, self::INVALID_REQUEST, 'Identifiant de requête invalide.');
        }
        if (!isset($message['method'])) {
            return null; // réponse du client à une requête serveur : ignorée
        }
        if (!is_string($message['method'])) {
            return $this->failure($id, self::INVALID_REQUEST, 'Méthode invalide.');
        }
        if (!$hasId) {
            return null; // notification (ex. notifications/initialized)
        }

        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return $this->failure($id, self::INVALID_PARAMS, 'Paramètres invalides.');
        }

        return match ($message['method']) {
            'initialize' => $this->success($id, $this->initialize($params)),
            'ping' => $this->success($id, new \stdClass()),
            'tools/list' => $this->success($id, ['tools' => $this->tools()]),
            'tools/call' => $this->callTool($id, $params),
            default => $this->failure($id, self::METHOD_NOT_FOUND, 'Méthode inconnue : ' . $message['method'] . '.'),
        };
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = is_string($requested) && in_array($requested, self::SUPPORTED_VERSIONS, true)
            ? $requested
            : self::SUPPORTED_VERSIONS[0];
        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'actions-vibe', 'version' => '1.0.0'],
            'instructions' => 'Gestion de tâches et de créneaux réservés. Les créneaux représentent des réunions, identifiées par leur catégorie et leur identifiant externe ; leurs heures doivent inclure un fuseau horaire.',
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function callTool(int|string $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($args) || ($args !== [] && array_is_list($args))) {
            return $this->failure($id, self::INVALID_PARAMS, 'Appel d\'outil invalide.');
        }

        $taskId = $args['id'] ?? null;
        $fields = array_diff_key($args, ['id' => true]);
        $needsId = in_array($name, ['get_task', 'update_task', 'delete_task', 'get_project', 'update_project', 'delete_project'], true);
        if ($needsId && (!is_int($taskId) || $taskId < 1)) {
            return $this->success($id, $this->toolResult(['error' => [
                'code' => 'validation_failed',
                'message' => 'Données invalides.',
                'details' => ['id' => 'Identifiant requis (entier positif).'],
            ]], true));
        }
        if ($name === 'delete_reserved_slot'
            && (!is_string($args['category'] ?? null) || !is_string($args['external_id'] ?? null))
        ) {
            return $this->success($id, $this->toolResult(['error' => [
                'code' => 'validation_failed',
                'message' => 'Données invalides.',
                'details' => ['category' => 'La catégorie et l’identifiant externe sont obligatoires.'],
            ]], true));
        }

        $response = match ($name) {
            'list_tasks' => $this->api->handle('GET', '/api/tasks', array_intersect_key($args, ['category' => 1, 'status' => 1])),
            'get_task' => $this->api->handle('GET', "/api/tasks/$taskId"),
            'create_task' => $this->api->handle('POST', '/api/tasks', [], $this->encode($fields)),
            'update_task' => $this->api->handle('PATCH', "/api/tasks/$taskId", [], $this->encode($fields)),
            'delete_task' => $this->api->handle('DELETE', "/api/tasks/$taskId"),
            'list_projects' => $this->projectApi->handle('GET', '/api/projects', array_intersect_key($args, ['category' => 1])),
            'get_project' => $this->projectApi->handle('GET', "/api/projects/$taskId"),
            'create_project' => $this->projectApi->handle('POST', '/api/projects', [], $this->encode($fields)),
            'update_project' => $this->projectApi->handle('PATCH', "/api/projects/$taskId", [], $this->encode($fields)),
            'delete_project' => $this->projectApi->handle('DELETE', "/api/projects/$taskId"),
            'upsert_reserved_slot' => $this->reservedSlotApi->handle('POST', '/api/v1/reserved-slots', [], $this->encode($args)),
            'import_reserved_slots' => $this->reservedSlotApi->handle('POST', '/api/v1/reserved-slots/batch', [], $this->encode($args)),
            'list_reserved_slots' => $this->reservedSlotApi->handle(
                'GET',
                '/api/v1/reserved-slots',
                array_intersect_key($args, ['start' => 1, 'end' => 1, 'category' => 1]),
            ),
            'delete_reserved_slot' => $this->reservedSlotApi->handle(
                'DELETE',
                '/api/v1/reserved-slots/' . rawurlencode((string) $args['category']) . '/' . rawurlencode((string) $args['external_id']),
            ),
            'read_agenda' => $this->agendaApi->handle(
                'GET',
                '/api/v1/agenda',
                array_intersect_key($args, ['start' => 1, 'end' => 1, 'category' => 1]),
            ),
            default => null,
        };
        if ($response === null) {
            return $this->failure($id, self::INVALID_PARAMS, 'Outil inconnu : ' . $name . '.');
        }

        $isError = $response['status'] >= 400;
        $body = $response['body'] ?? ($name === 'delete_reserved_slot'
            ? ['data' => ['deleted' => true, 'category' => $args['category'], 'external_id' => $args['external_id']]]
            : ['data' => ['deleted' => true, 'id' => $taskId]]);
        return $this->success($id, $this->toolResult($body, $isError));
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function toolResult(array $body, bool $isError): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $this->encode($body, true)]],
            'isError' => $isError,
        ];
    }

    /** @param array<string,mixed> $data */
    private function encode(array $data, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | ($pretty ? JSON_PRETTY_PRINT : 0);
        return $data === [] ? '{}' : json_encode($data, $flags);
    }

    /** @return list<array<string,mixed>> */
    private function tools(): array
    {
        $category = ['type' => 'string', 'enum' => ['Pro', 'Perso'], 'description' => 'Catégorie (déduite du projet si la tâche en a un).'];
        $status = ['type' => 'string', 'enum' => ['a_faire', 'scheduled', 'en_cours', 'terminee'], 'description' => 'Statut de la tâche (vocabulaire historique).'];
        $idProp = ['type' => 'integer', 'minimum' => 1, 'description' => 'Identifiant de la tâche.'];
        $projectId = ['type' => 'integer', 'minimum' => 1, 'description' => 'Identifiant du projet.'];
        $projectFields = [
            'name' => ['type' => 'string', 'description' => 'Nom unique du projet (255 caractères max).'],
            'category' => ['type' => 'string', 'enum' => ['Pro', 'Perso'], 'description' => 'Catégorie du projet.'],
        ];
        $slotFields = [
            'title' => ['type' => 'string', 'description' => 'Titre de la réunion (1 à 255 caractères).'],
            'starts_at' => ['type' => 'string', 'description' => 'Début RFC 3339 avec fuseau explicite, à la seconde, par exemple 2026-11-28T09:00:00Z.'],
            'ends_at' => ['type' => 'string', 'description' => 'Fin RFC 3339 avec fuseau explicite, au moins une minute après le début.'],
            'category' => ['type' => 'string', 'enum' => ['Pro', 'Perso'], 'description' => 'Catégorie du calendrier source.'],
            'external_id' => ['type' => 'string', 'description' => 'Identifiant stable de la réunion, unique dans cette catégorie.'],
        ];
        $slotKeyFields = [
            'category' => $slotFields['category'],
            'external_id' => $slotFields['external_id'],
        ];
        $fields = [
            'title' => ['type' => 'string', 'description' => 'Titre (obligatoire à la création).'],
            'category' => $category,
            'importance' => ['type' => 'string', 'enum' => ['Mineure', 'Majeure', 'Critique'], 'description' => 'Importance (défaut : Mineure).'],
            'due_date' => ['type' => ['string', 'null'], 'description' => 'Date butée au format AAAA-MM-JJ.'],
            'recurrence' => [
                'type' => ['string', 'null'],
                'enum' => ['quotidienne', 'hebdomadaire', 'mensuelle', 'annuelle', null],
                'description' => 'Périodicité (exige une date butée). À la clôture, la tâche suivante est créée.',
            ],
            'duration_minutes' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'Durée estimée en minutes.'],
            'description' => ['type' => ['string', 'null'], 'description' => 'Description libre.'],
            'project' => ['type' => ['string', 'null'], 'description' => 'Nom d\'un projet existant (voir list_projects). La catégorie de la tâche est alors celle du projet.'],
            'conclusions' => ['type' => ['string', 'null'], 'description' => 'Conclusions, enseignements ou résultat de la tâche.'],
            'scheduled_start' => ['type' => ['string', 'null'], 'description' => 'Début RFC 3339 avec fuseau explicite, à la seconde.'],
            'scheduled_end' => ['type' => ['string', 'null'], 'description' => 'Fin exclusive RFC 3339 avec fuseau explicite, après le début.'],
            'requirements' => [
                'type' => 'array',
                'items' => ['type' => 'integer', 'minimum' => 1],
                'description' => 'Identifiants des tâches prérequises (remplace la liste existante ; les cycles sont refusés).',
            ],
        ];

        return [
            [
                'name' => 'create_task',
                'description' => 'Crée une tâche (statut initial : a_faire).',
                'inputSchema' => ['type' => 'object', 'properties' => $fields, 'required' => ['title', 'category']],
            ],
            [
                'name' => 'list_tasks',
                'description' => 'Liste les tâches avec leurs prérequis, avec filtres optionnels.',
                'inputSchema' => ['type' => 'object', 'properties' => ['category' => $category, 'status' => $status]],
            ],
            [
                'name' => 'get_task',
                'description' => 'Consulte une tâche et ses prérequis.',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $idProp], 'required' => ['id']],
            ],
            [
                'name' => 'update_task',
                'description' => 'Modifie les champs fournis. Une tâche à faire peut être démarrée, terminée ou planifiée ; '
                    . 'une tâche planifiée peut être déplacée, déplanifiée, démarrée ou terminée. '
                    . 'Une tâche en cours peut être abandonnée ou terminée, une tâche terminée rouverte. '
                    . 'Pour planifier, fournir scheduled_start et scheduled_end. '
                    . 'Terminer une tâche périodique crée l\'occurrence suivante.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['id' => $idProp] + $fields + ['status' => $status],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'delete_task',
                'description' => 'Supprime une tâche (les liens de dépendance associés sont retirés).',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $idProp], 'required' => ['id']],
            ],
            [
                'name' => 'list_projects',
                'description' => 'Liste les projets configurés (nom, catégorie Pro/Perso, nombre de tâches).',
                'inputSchema' => ['type' => 'object', 'properties' => ['category' => $category]],
            ],
            [
                'name' => 'get_project',
                'description' => 'Consulte un projet.',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $projectId], 'required' => ['id']],
            ],
            [
                'name' => 'create_project',
                'description' => 'Crée un projet ; ses tâches héritent de sa catégorie.',
                'inputSchema' => ['type' => 'object', 'properties' => $projectFields, 'required' => ['name', 'category']],
            ],
            [
                'name' => 'update_project',
                'description' => 'Renomme un projet ou change sa catégorie (appliquée à toutes ses tâches).',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $projectId] + $projectFields, 'required' => ['id']],
            ],
            [
                'name' => 'delete_project',
                'description' => 'Supprime un projet (refusé tant que des tâches y sont rattachées).',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $projectId], 'required' => ['id']],
            ],
            [
                'name' => 'read_agenda',
                'description' => 'Lit les réunions et tâches planifiées qui chevauchent la période [start, end), triées par heure de début. Les dates doivent être RFC 3339 avec fuseau explicite ; la période est limitée à 31 jours. Filtre facultatif : catégorie Pro ou Perso. Chaque élément indique les conflits et les tâches dont le créneau est dépassé.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'start' => ['type' => 'string', 'description' => 'Début inclus, instant RFC 3339 avec fuseau explicite, par exemple 2026-11-28T00:00:00Z.'],
                        'end' => ['type' => 'string', 'description' => 'Fin exclue, instant RFC 3339 avec fuseau explicite, après start et au plus 31 jours plus tard.'],
                        'category' => $slotFields['category'],
                    ],
                    'required' => ['start', 'end'],
                ],
            ],
            [
                'name' => 'upsert_reserved_slot',
                'description' => 'Crée ou met à jour une réunion à partir de la clé catégorie + identifiant externe. Les conflits avec des tâches planifiées sont signalés, mais n’empêchent pas l’enregistrement.',
                'inputSchema' => ['type' => 'object', 'properties' => $slotFields, 'required' => ['title', 'starts_at', 'ends_at', 'category', 'external_id']],
            ],
            [
                'name' => 'import_reserved_slots',
                'description' => 'Importe jusqu’à 100 réunions en une fois. Chaque élément est créé, mis à jour ou rejeté individuellement ; une erreur sur un élément ne bloque pas les autres.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'maxItems' => ReservedSlotApi::BATCH_LIMIT,
                            'items' => ['type' => 'object', 'properties' => $slotFields, 'required' => ['title', 'starts_at', 'ends_at', 'category', 'external_id']],
                            'description' => 'Réunions à importer, au maximum 100.',
                        ],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'name' => 'list_reserved_slots',
                'description' => 'Liste les réunions qui chevauchent la période demandée ; les bornes doivent être des instants RFC 3339 avec fuseau explicite. La catégorie est facultative.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'start' => ['type' => 'string', 'description' => 'Début de période RFC 3339 avec fuseau explicite.'],
                        'end' => ['type' => 'string', 'description' => 'Fin exclusive de période RFC 3339, postérieure au début.'],
                        'category' => $slotFields['category'],
                    ],
                    'required' => ['start', 'end'],
                ],
            ],
            [
                'name' => 'delete_reserved_slot',
                'description' => 'Supprime explicitement une réunion à partir de sa catégorie et de son identifiant externe. Une clé inconnue retourne une erreur.',
                'inputSchema' => ['type' => 'object', 'properties' => $slotKeyFields, 'required' => ['category', 'external_id']],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function success(int|string $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string,mixed> */
    private function failure(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @param array<mixed> $payload
     * @return array{status:int,headers:array<string,string>,body:?string}
     */
    private function json(array $payload, int $status = 200): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array{status:int,headers:array<string,string>,body:?string} */
    private function accepted(): array
    {
        return ['status' => 202, 'headers' => [], 'body' => null];
    }
}
