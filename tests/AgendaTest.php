<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Api\ProjectApi;
use App\Api\TaskApi;
use App\Agenda\ReservedSlotRepository;
use App\Task\DependencyRepository;
use App\Task\ProjectRepository;
use App\Task\TaskRepository;
use App\Web\Portal;
use App\Web\Session;

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('now', static fn(): string => '2026-12-01 12:00:00');
$pdo->exec('CREATE TABLE task (
    id INTEGER PRIMARY KEY, title TEXT, category TEXT, importance TEXT, due_date TEXT, recurrence TEXT,
    duration_minutes INTEGER, description TEXT, project TEXT, conclusions TEXT, status TEXT, completed_at TEXT,
    scheduled_start TEXT, scheduled_end TEXT, updated_at TEXT
)');
$pdo->exec('CREATE TABLE task_dependency (task_id INTEGER, required_task_id INTEGER)');
$pdo->exec('CREATE TABLE project (id INTEGER PRIMARY KEY, name TEXT, category TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE reserved_slot (
    id INTEGER PRIMARY KEY, title TEXT, starts_at TEXT, ends_at TEXT, category TEXT, external_id TEXT,
    created_at TEXT, updated_at TEXT
)');
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end)
    VALUES (1, 'Tâche à cheval', 'Pro', 'Mineure', 'scheduled', '2026-12-01T22:30:00Z', '2026-12-02T01:30:00Z')");
$pdo->exec("INSERT INTO reserved_slot (id, title, starts_at, ends_at, category, external_id)
    VALUES (1, 'Réunion conflit', '2026-12-01T23:00:00Z', '2026-12-02T00:00:00Z', 'Perso', 'meeting-1')");

$projects = new ProjectRepository($pdo);
$portal = new Portal(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    new Session(),
    null,
    new ReservedSlotRepository($pdo),
);
$body = $portal->handle('GET', '/agenda', ['semaine' => '2026-W49'])['body'];
check('agenda navigable par semaine ISO', str_contains($body, 'semaine=2026-W48') && str_contains($body, 'semaine=2026-W50'));
check('tâche et réunion portent un libellé de catégorie', str_contains($body, 'Tâche · Pro') && str_contains($body, 'Réunion · Perso'));
check('plage à cheval et conflit signalés', substr_count($body, 'Tâche à cheval') === 2 && str_contains($body, 'Conflit avec'));

$empty = $portal->handle('GET', '/agenda', ['semaine' => '2027-W01'])['body'];
check('semaine vide explicitement signalée', str_contains($empty, 'Aucune réunion ni tâche planifiée cette semaine.'));

exit($failures === 0 ? 0 : 1);
