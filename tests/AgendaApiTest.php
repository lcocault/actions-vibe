<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Agenda\AgendaRepository;
use App\Api\AgendaApi;
use App\Api\ProjectApi;
use App\Api\ReservedSlotApi;
use App\Api\TaskApi;
use App\Mcp\McpServer;
use App\Agenda\ReservedSlotRepository;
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
$pdo->exec('CREATE TABLE task (id INTEGER PRIMARY KEY, title TEXT, category TEXT, status TEXT, scheduled_start TEXT, scheduled_end TEXT)');
$pdo->exec('CREATE TABLE reserved_slot (
    id INTEGER PRIMARY KEY, title TEXT, starts_at TEXT, ends_at TEXT, category TEXT, external_id TEXT,
    created_at TEXT, updated_at TEXT
)');
$pdo->exec("INSERT INTO task VALUES
    (1, 'Tâche Pro', 'Pro', 'scheduled', '2026-11-28T09:00:00Z', '2026-11-28T10:00:00Z'),
    (2, 'Tâche Perso', 'Perso', 'scheduled', '2026-11-28T09:30:00Z', '2026-11-28T10:30:00Z'),
    (3, 'Adjacente au début', 'Pro', 'scheduled', '2026-11-28T08:30:00Z', '2026-11-28T09:00:00Z'),
    (4, 'Jusqu’à la fin', 'Pro', 'scheduled', '2026-11-28T10:30:00Z', '2026-11-28T11:00:00Z'),
    (5, 'Après la fin', 'Pro', 'scheduled', '2026-11-28T11:00:00Z', '2026-11-28T12:00:00Z')");
$pdo->exec("INSERT INTO reserved_slot VALUES
    (1, 'Réunion Perso', '2026-11-28T09:45:00Z', '2026-11-28T10:15:00Z', 'Perso', 'meeting-1', NULL, NULL)");

$repository = new AgendaRepository($pdo);
$api = new AgendaApi($repository);
$start = '2026-11-28T09:00:00Z';
$end = '2026-11-28T11:00:00Z';
$response = $api->handle('GET', '/api/v1/agenda', ['start' => $start, 'end' => $end]);
check('REST renvoie tâches et réunions fusionnées en ordre chronologique',
    $response['status'] === 200
    && array_column($response['body']['data'], 'title') === ['Tâche Pro', 'Tâche Perso', 'Réunion Perso', 'Jusqu’à la fin']
    && $response['body']['limit_days'] === 31);
check('plages adjacentes aux bornes exclues et chevauchements inclus',
    !in_array('Adjacente au début', array_column($response['body']['data'], 'title'), true)
    && !in_array('Après la fin', array_column($response['body']['data'], 'title'), true)
    && in_array('Jusqu’à la fin', array_column($response['body']['data'], 'title'), true));
check('conflit marqué sur la tâche et la réunion',
    $response['body']['data'][1]['conflict'] && $response['body']['data'][2]['conflict']);
$filtered = $api->handle('GET', '/api/v1/agenda', ['start' => $start, 'end' => $end, 'category' => 'Perso']);
check('filtre de catégorie appliqué à tous les éléments',
    $filtered['status'] === 200 && array_column($filtered['body']['data'], 'title') === ['Tâche Perso', 'Réunion Perso']
    && $filtered['body']['data'][0]['conflict'] && $filtered['body']['data'][1]['conflict']);
$filteredPro = $api->handle('GET', '/api/v1/agenda', ['start' => $start, 'end' => $end, 'category' => 'Pro']);
check('conflit conservé lorsqu’un élément de l’autre catégorie est filtré',
    $filteredPro['status'] === 200 && $filteredPro['body']['data'][0]['conflict']);
$tooLong = $api->handle('GET', '/api/v1/agenda', [
    'start' => $start,
    'end' => '2026-12-30T09:00:00Z',
]);
check('période de plus de 31 jours refusée', $tooLong['status'] === 422 && isset($tooLong['body']['error']['details']['end']));
$badCategory = $api->handle('GET', '/api/v1/agenda', ['start' => $start, 'end' => $end, 'category' => 'Autre']);
check('catégorie invalide refusée', $badCategory['status'] === 422 && isset($badCategory['body']['error']['details']['category']));

$projects = new ProjectRepository($pdo);
$mcp = new McpServer(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    new ReservedSlotApi(new ReservedSlotRepository($pdo)),
    $api,
);
$listed = json_decode($mcp->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))['body'], true);
$tool = array_values(array_filter($listed['result']['tools'], static fn(array $item): bool => $item['name'] === 'read_agenda'))[0] ?? null;
check('MCP décrit son outil de lecture agenda', is_array($tool)
    && isset($tool['inputSchema']['properties']['start'], $tool['inputSchema']['properties']['end']));
$called = json_decode($mcp->handle('POST', json_encode([
    'jsonrpc' => '2.0',
    'id' => 2,
    'method' => 'tools/call',
    'params' => ['name' => 'read_agenda', 'arguments' => ['start' => $start, 'end' => $end]],
]))['body'], true);
$result = json_decode($called['result']['content'][0]['text'] ?? 'null', true);
check('MCP lit le même agenda consolidé que REST',
    !($called['result']['isError'] ?? true) && array_column($result['data'], 'title') === array_column($response['body']['data'], 'title'));

exit($failures === 0 ? 0 : 1);
