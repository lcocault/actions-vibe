<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Api\ProjectApi;
use App\Api\TaskApi;
use App\Agenda\AgendaRepository;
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
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end)
    VALUES
    (2, 'Borne début', 'Pro', 'Mineure', 'scheduled', '2026-11-29T23:00:00Z', '2026-11-30T00:30:00Z'),
    (3, 'Borne fin', 'Pro', 'Mineure', 'scheduled', '2026-12-06T23:00:00Z', '2026-12-07T00:00:00Z'),
    (4, 'Adjacent début', 'Perso', 'Mineure', 'scheduled', '2026-11-29T22:00:00Z', '2026-11-29T23:00:00Z'),
    (5, 'Dépassement', 'Pro', 'Mineure', 'scheduled', '2020-12-08T10:00:00Z', '2020-12-08T11:00:00Z'),
    (6, 'Passage été', 'Pro', 'Mineure', 'scheduled', '2026-03-29T00:30:00Z', '2026-03-29T02:30:00Z'),
    (7, 'Passage hiver', 'Perso', 'Mineure', 'scheduled', '2026-10-25T00:30:00Z', '2026-10-25T02:30:00Z')");
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end)
    VALUES
    (8, 'Chevauchement A', 'Pro', 'Mineure', 'scheduled', '2026-12-01T08:00:00Z', '2026-12-01T09:00:00Z'),
    (9, 'Chevauchement B', 'Perso', 'Mineure', 'scheduled', '2026-12-01T08:30:00Z', '2026-12-01T09:30:00Z')");
$pdo->exec("INSERT INTO reserved_slot (id, title, starts_at, ends_at, category, external_id)
    VALUES
    (2, 'Borne réunion', '2026-12-06T22:30:00Z', '2026-12-06T23:30:00Z', 'Perso', 'meeting-2'),
    (3, 'Adjacent réunion', '2026-12-06T23:00:00Z', '2026-12-07T00:00:00Z', 'Pro', 'meeting-3'),
    (4, 'Chevauchement réunion', '2026-12-01T09:00:00Z', '2026-12-01T10:00:00Z', 'Pro', 'meeting-4')");

$projects = new ProjectRepository($pdo);
$portal = new Portal(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    new Session(),
    new AgendaRepository($pdo),
);
$body = $portal->handle('GET', '/agenda', ['semaine' => '2026-W49'])['body'];
check('agenda navigable par semaine ISO', str_contains($body, 'semaine=2026-W48') && str_contains($body, 'semaine=2026-W50'));
check('tâche et réunion portent une pastille de catégorie', str_contains($body, 'Tâche · <span class="cat cat-pro icon-indicator has-tooltip" tabindex="0" role="img" aria-label="Pro">')
    && str_contains($body, 'Réunion · <span class="cat cat-perso icon-indicator has-tooltip" tabindex="0" role="img" aria-label="Perso">')
    && str_contains($body, '<span class="tooltip" aria-hidden="true">Pro</span>')
    && str_contains($body, '<span class="tooltip" aria-hidden="true">Perso</span>'));
check('plage à cheval et conflit signalés',
    substr_count($body, 'href="/tasks/1">Tâche à cheval</a>') === 2 && str_contains($body, 'Conflit avec'));
check('grille horaire affiche les heures et les éléments hors plage',
    str_contains($body, '07:00') && str_contains($body, '20:00') && str_contains($body, '21:00')
    && str_contains($body, 'Après 21:00') && str_contains($body, 'Avant 07:00'));
check('élément traversant minuit découpé et annoté',
    str_contains($body, 'Commence avant ce jour') && str_contains($body, 'Continue le jour suivant'));
check('chevauchements positionnés côte à côte aux heures exactes',
    str_contains($body, 'Chevauchement A</a>') && str_contains($body, 'grid-row: 121 / 181; grid-column: 1')
    && str_contains($body, 'Chevauchement B</a>') && str_contains($body, 'grid-row: 151 / 211; grid-column: 2'));
check('titre et heure compacts restent accessibles et cliquables',
    str_contains($body, 'aria-label="Tâche, Chevauchement A, Pro, 01/12 09:00–10:00"')
    && str_contains($body, 'title="Tâche, Chevauchement A, Pro, 01/12 09:00–10:00"')
    && str_contains($body, 'class="agenda-title" href="/tasks/8">Chevauchement A</a>'));
check('bornes de période incluses et intervalles adjacents exclus',
    str_contains($body, 'Borne début') && !str_contains($body, 'Borne fin') && !str_contains($body, 'Adjacent début')
    && str_contains($body, 'Borne réunion') && !str_contains($body, 'Adjacent réunion'));
check('filtre Pro et conservation dans la navigation',
    str_contains($portal->handle('GET', '/agenda', ['semaine' => '2026-W49', 'categorie' => 'Pro'])['body'], 'categorie=Pro')
    && !str_contains($portal->handle('GET', '/agenda', ['semaine' => '2026-W49', 'categorie' => 'Pro'])['body'], 'Réunion conflit'));
check('filtre Perso', str_contains(
    $portal->handle('GET', '/agenda', ['semaine' => '2026-W49', 'categorie' => 'Perso'])['body'],
    'Réunion conflit',
));
check('conflit conservé même si la tâche est cachée par le filtre de catégorie',
    str_contains($portal->handle('GET', '/agenda', ['semaine' => '2026-W49', 'categorie' => 'Perso'])['body'], 'Conflit avec une tâche'));
check('filtre toutes accepté', $portal->handle('GET', '/agenda', ['semaine' => '2026-W49', 'categorie' => ''])['status'] === 200);
check('catégorie invalide refusée', $portal->handle('GET', '/agenda', ['categorie' => 'Autre'])['status'] === 422);

$empty = $portal->handle('GET', '/agenda', ['semaine' => '2027-W01'])['body'];
check('semaine vide explicitement signalée avec sa grille',
    str_contains($empty, 'Aucune réunion ni tâche planifiée cette semaine.') && str_contains($empty, 'agenda-calendar'));

$summer = $portal->handle('GET', '/agenda', ['semaine' => '2026-W13'])['body'];
check('heure dété affichée le bon jour', str_contains($summer, 'Passage été') && str_contains($summer, '01:30–04:30'));
check('élément de changement d’heure placé dans le bon jour',
    preg_match('/<section class="agenda-day" data-date="2026-03-29".*?Passage été.*?<\/section>/s', $summer) === 1);
$winter = $portal->handle('GET', '/agenda', ['semaine' => '2026-W43'])['body'];
check('heure dhiver affichée le bon jour', str_contains($winter, 'Passage hiver') && str_contains($winter, '02:30–03:30'));
check('élément de retour à l’heure d’hiver placé dans le bon jour',
    preg_match('/<section class="agenda-day" data-date="2026-10-25".*?Passage hiver.*?<\/section>/s', $winter) === 1);
$overdue = $portal->handle('GET', '/agenda', ['semaine' => '2020-W50'])['body'];
check('plage dépassée signalée', str_contains($overdue, 'Dépassement') && str_contains($overdue, 'Créneau dépassé'));

$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Paris'));
$currentWeek = $portal->handle('GET', '/agenda', ['semaine' => $now->format('o-\WW')])['body'];
$withinVisibleHours = $now >= $now->setTime(7, 0) && $now <= $now->setTime(21, 0);
check('ligne de l’heure courante calculée côté serveur',
    str_contains($currentWeek, 'aria-label="Heure actuelle"') === $withinVisibleHours);

exit($failures === 0 ? 0 : 1);
