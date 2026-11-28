<?php

declare(strict_types=1);

// Test REST des créneaux réservés sans serveur : php tests/ReservedSlotApiTest.php.

require __DIR__ . '/../src/autoload.php';

use App\Agenda\ReservedSlotRepository;
use App\Agenda\AgendaRepository;
use App\Api\AgendaApi;
use App\Api\ProjectApi;
use App\Api\ReservedSlotApi;
use App\Api\TaskApi;
use App\Mcp\McpServer;
use App\Task\DependencyRepository;
use App\Task\ProjectRepository;
use App\Task\TaskRepository;

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('clock_timestamp', static fn(): string => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'));
$pdo->exec(
    "CREATE TABLE reserved_slot (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
        category TEXT NOT NULL, external_id TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (category, external_id)
    )"
);
$pdo->exec("CREATE TABLE task (id INTEGER PRIMARY KEY, title TEXT, status TEXT, scheduled_start TEXT, scheduled_end TEXT)");
$pdo->exec("INSERT INTO task VALUES (1, 'Tâche planifiée', 'scheduled', '2026-11-28T09:30:00Z', '2026-11-28T10:30:00Z')");
$api = new ReservedSlotApi(new ReservedSlotRepository($pdo));
$slot = [
    'title' => 'Réunion',
    'starts_at' => '2026-11-28T09:00:00+00:00',
    'ends_at' => '2026-11-28T10:00:00+00:00',
    'category' => 'Pro',
    'external_id' => 'agenda:event-1',
];

$created = $api->handle('POST', '/api/v1/reserved-slots', [], json_encode($slot));
check('POST upsert crée et signale les conflits', $created['status'] === 201
    && $created['body']['outcome'] === 'created'
    && ($created['body']['conflicts'][0]['id'] ?? null) === 1);
$updated = $api->handle('POST', '/api/v1/reserved-slots', [], json_encode(array_replace($slot, ['title' => 'Réunion modifiée'])));
check('POST upsert met à jour la même clé', $updated['status'] === 200
    && $updated['body']['outcome'] === 'updated'
    && $updated['body']['data']['title'] === 'Réunion modifiée');
$put = $api->handle('PUT', '/api/v1/reserved-slots/Pro/agenda%3Aevent-1', [], json_encode([
    'title' => 'Réunion PUT',
    'starts_at' => '2026-11-28T09:00:00Z',
    'ends_at' => '2026-11-28T10:00:00Z',
]));
check('PUT upsert utilise la clé du chemin', $put['status'] === 200
    && $put['body']['outcome'] === 'updated'
    && $put['body']['data']['external_id'] === 'agenda:event-1');
$batch = $api->handle('POST', '/api/v1/reserved-slots/batch', [], json_encode(['items' => [
    array_replace($slot, ['external_id' => 'batch-valid']),
    array_replace($slot, ['external_id' => 'batch-invalid', 'ends_at' => 'pas une date']),
    array_replace($slot, ['external_id' => 'batch-also-valid', 'category' => 'Perso']),
]]));
check('lot traite les éléments valides malgré un élément rejeté', $batch['status'] === 200
    && array_column($batch['body']['data'], 'status') === ['created', 'rejected', 'created']
    && isset($batch['body']['data'][1]['error']['details']['ends_at'])
    && ($batch['body']['data'][0]['conflicts'][0]['id'] ?? null) === 1);
$list = $api->handle('GET', '/api/v1/reserved-slots', [
    'start' => '2026-11-28T09:15:00Z',
    'end' => '2026-11-28T10:15:00Z',
    'category' => 'Pro',
]);
check('GET filtre la période chevauchante et la catégorie', $list['status'] === 200
    && count($list['body']['data']) === 2
    && array_column($list['body']['data'], 'external_id') === ['agenda:event-1', 'batch-valid']);
$badPeriod = $api->handle('GET', '/api/v1/reserved-slots', ['start' => '2026-11-28T10:00:00Z', 'end' => '2026-11-28T09:00:00Z']);
check('période invalide -> erreur structurée', $badPeriod['status'] === 422 && isset($badPeriod['body']['error']['details']['end']));
$deleted = $api->handle('DELETE', '/api/v1/reserved-slots/Pro/agenda%3Aevent-1');
check('DELETE supprime par catégorie et identifiant externe', $deleted['status'] === 204);
$missing = $api->handle('DELETE', '/api/v1/reserved-slots/Pro/agenda%3Aevent-1');
check('DELETE absent -> 404 structuré', $missing['status'] === 404 && $missing['body']['error']['code'] === 'not_found');
$tooMany = $api->handle('POST', '/api/v1/reserved-slots/batch', [], json_encode(['items' => array_fill(0, ReservedSlotApi::BATCH_LIMIT + 1, $slot)]));
check('lot au-delà de la limite -> 422', $tooMany['status'] === 422 && isset($tooMany['body']['error']['details']['items']));

$projects = new ProjectRepository($pdo);
$mcp = new McpServer(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    $api,
    new AgendaApi(new AgendaRepository($pdo)),
);
$listedTools = json_decode($mcp->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))['body'], true);
$slotToolNames = array_intersect(
    ['upsert_reserved_slot', 'import_reserved_slots', 'list_reserved_slots', 'delete_reserved_slot'],
    array_column($listedTools['result']['tools'] ?? [], 'name'),
);
check('MCP liste les quatre outils de créneaux avec schémas', count($slotToolNames) === 4
    && count(array_filter($listedTools['result']['tools'], static fn(array $tool): bool => in_array($tool['name'], $slotToolNames, true) && isset($tool['inputSchema']['properties']))) === 4);
$mcpResult = json_decode($mcp->handle('POST', json_encode([
    'jsonrpc' => '2.0',
    'id' => 2,
    'method' => 'tools/call',
    'params' => ['name' => 'upsert_reserved_slot', 'arguments' => $slot],
]))['body'], true);
$mcpSlot = json_decode($mcpResult['result']['content'][0]['text'] ?? 'null', true);
check('MCP upsert délègue à la même API réservée', !($mcpResult['result']['isError'] ?? true) && $mcpSlot['outcome'] === 'created');

exit($failures === 0 ? 0 : 1);
