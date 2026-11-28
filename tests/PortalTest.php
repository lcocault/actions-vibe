<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Api\ProjectApi;
use App\Api\TaskApi;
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
$pdo->exec('CREATE TABLE task (
    id INTEGER PRIMARY KEY, title TEXT, category TEXT, importance TEXT, due_date TEXT, recurrence TEXT,
    duration_minutes INTEGER, description TEXT, project TEXT, conclusions TEXT, status TEXT, completed_at TEXT,
    scheduled_start TEXT, scheduled_end TEXT
)');
$pdo->exec('CREATE TABLE task_dependency (task_id INTEGER, required_task_id INTEGER)');
$pdo->exec('CREATE TABLE project (id INTEGER PRIMARY KEY, name TEXT, category TEXT, updated_at TEXT)');
$pdo->exec("INSERT INTO project (id, name, category) VALUES (1, 'Alpha', 'Pro')");
$insert = $pdo->prepare(
    'INSERT INTO task (id, title, category, importance, status, completed_at) VALUES (?, ?, ?, ?, ?, ?)',
);
$insert->execute([1, 'À faire', 'Pro', 'Mineure', 'todo', null]);
$insert->execute([2, 'En cours', 'Pro', 'Mineure', 'in_progress', null]);
$insert->execute([3, 'Terminée', 'Pro', 'Mineure', 'done', '2026-10-30']);
$globalTask = $pdo->prepare(
    'INSERT INTO task (id, title, category, importance, project, status, completed_at, duration_minutes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
);
$globalTask->execute([4, 'Action Alpha', 'Pro', 'Critique', 'Alpha', 'todo', null, 90]);
$globalTask->execute([5, 'Action Beta', 'Perso', 'Critique', 'Beta', 'in_progress', null, 60]);
$globalTask->execute([6, 'Action terminée', 'Pro', 'Critique', 'Gamma', 'done', '2026-10-30', 300]);
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end) VALUES (7, 'Planifiée', 'Pro', 'Mineure', 'scheduled', '2020-01-01T10:00:00Z', '2020-01-01T11:00:00Z')");
$pdo->exec('CREATE TABLE reserved_slot (id INTEGER PRIMARY KEY, title TEXT, starts_at TEXT, ends_at TEXT)');

$projects = new ProjectRepository($pdo);
$api = new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects);
$session = new Session();
$portal = new Portal($api, new ProjectApi($projects), $session);

$default = $portal->handle('GET', '/')['body'];
check('liste par défaut exclut les tâches terminées', str_contains($default, '<a href="/tasks/1">À faire</a>') && str_contains($default, '<a href="/tasks/2">En cours</a>') && !str_contains($default, '<a href="/tasks/3">Terminée</a>'));
check('le menu propose les tâches en cours', str_contains($default, 'href="/?status=en_cours">En cours</a>'));

$inProgress = $portal->handle('GET', '/', ['status' => 'en_cours'])['body'];
check('la liste en cours ne montre que les tâches en cours', str_contains($inProgress, '<a href="/tasks/2">En cours</a>') && !str_contains($inProgress, '<a href="/tasks/1">À faire</a>') && !str_contains($inProgress, '<a href="/tasks/3">Terminée</a>'));

$all = $portal->handle('GET', '/', ['status' => 'all'])['body'];
check('le filtre toutes affiche aussi les tâches terminées', str_contains($all, '<a href="/tasks/1">À faire</a>') && str_contains($all, '<a href="/tasks/2">En cours</a>') && str_contains($all, '<a href="/tasks/3">Terminée</a>'));
check('statut planifié disponible dans le filtre', str_contains($all, '<option value="scheduled"'));
$scheduled = $portal->handle('GET', '/tasks/7')['body'];
check('planification affichée en heure de Paris et dépassée', str_contains($scheduled, '01/01/2020 11:00:00') && str_contains($scheduled, 'créneau dépassé'));
check('actions planifiées démarrer et déplanifier', str_contains($scheduled, '>Démarrer</button>') && str_contains($scheduled, '>Déplanifier</button>'));
$todo = $portal->handle('GET', '/tasks/1')['body'];
$done = $portal->handle('GET', '/tasks/3')['body'];
check('aucune transition invalide pour à faire ou terminée', !str_contains($todo, 'name="status"') && !str_contains($done, 'name="status"'));
$apiError = $api->handle('PATCH', '/api/tasks/1', [], '{"status":"en_cours"}');
$portal->handle('POST', '/tasks/1/status', [], ['_csrf' => $session->csrfToken(), 'status' => 'en_cours']);
$errorPage = $portal->handle('GET', '/tasks/1')['body'];
check('refus de transition identique portail et API', $apiError['status'] === 409
    && str_contains($errorPage, htmlspecialchars($apiError['body']['error']['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));

$matrix = $portal->handle('GET', '/matrix')['body'];
check('la matrice globale est accessible depuis le menu', str_contains($matrix, 'href="/matrix">Matrice globale</a>') && str_contains($matrix, "Matrice d'Eisenhower globale"));
check('la matrice globale affiche la durée cumulée', str_contains($matrix, '2 h 30'));
$projectMatrix = $portal->handle('GET', '/projects/1')['body'];
check('la matrice du projet affiche sa durée cumulée', str_contains($projectMatrix, '1 h 30') && !str_contains($projectMatrix, '2 h 30'));
$selection = $portal->handle('GET', '/matrix', ['importance' => 'Critique', 'urgency' => 'later'])['body'];
check('la sélection globale agrège les projets et exclut les tâches terminées', str_contains($selection, 'Action Alpha') && str_contains($selection, 'Action Beta') && !str_contains($selection, 'Action terminée'));

exit($failures === 0 ? 0 : 1);
