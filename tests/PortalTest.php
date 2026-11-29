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
use App\Web\View;

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function hasIcon(string $html, string $label): bool
{
    $label = preg_quote(htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '/');
    return (bool) preg_match('/<(?:a|button|span)\b[^>]*aria-label="' . $label . '"[^>]*>'
        . '<svg class="icon" aria-hidden="true"[^>]*>.*?<\/svg>'
        . '<span class="tooltip" aria-hidden="true">' . $label . '<\/span><\/(?:a|button|span)>/s', $html);
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('now', static fn(): string => '2026-11-28 12:00:00');
$pdo->exec('CREATE TABLE task (
    id INTEGER PRIMARY KEY, title TEXT, category TEXT, importance TEXT, due_date TEXT, recurrence TEXT,
    duration_minutes INTEGER, description TEXT, project TEXT, conclusions TEXT, status TEXT, completed_at TEXT,
    scheduled_start TEXT, scheduled_end TEXT, updated_at TEXT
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
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end) VALUES
    (7, 'Planifiée', 'Pro', 'Mineure', 'scheduled', '2020-01-01T10:00:00Z', '2020-01-01T11:00:00Z'),
    (11, 'Sans durée', 'Pro', 'Mineure', 'todo', null, null)");
$dateUpdate = $pdo->prepare('UPDATE task SET due_date = ? WHERE id = ?');
$dateUpdate->execute([date('Y-m-d', strtotime('-1 day')), 1]);
$dateUpdate->execute([date('Y-m-d'), 2]);
$dateUpdate->execute([date('Y-m-d', strtotime('-1 day')), 3]);
$pdo->exec('CREATE TABLE reserved_slot (id INTEGER PRIMARY KEY, title TEXT, starts_at TEXT, ends_at TEXT)');

$projects = new ProjectRepository($pdo);
$api = new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects);
$session = new Session();
$portal = new Portal(
    $api,
    new ProjectApi($projects),
    $session,
    new AgendaRepository($pdo),
    null,
    new DateTimeImmutable('2026-11-28 12:00:00', new DateTimeZone('Europe/Paris')),
);

$default = $portal->handle('GET', '/')['body'];
check('thème automatique par défaut et formulaire sans JavaScript', str_contains($default, '<html lang="fr" data-theme="auto">')
    && str_contains($default, 'method="post" action="/theme"')
    && str_contains($default, '<option value="auto" selected>Automatique</option>'));
foreach (['light', 'dark', 'auto'] as $theme) {
    $response = $portal->handle('POST', '/theme', [], ['_csrf' => $session->csrfToken(), 'theme' => $theme, 'back' => '/agenda?view=week']);
    check("choix $theme mémorisé et retour à la page", $response['status'] === 303
        && $response['headers']['Location'] === '/agenda?view=week'
        && str_contains($response['headers']['Set-Cookie'], "theme=$theme; Max-Age=31536000; Path=/; HttpOnly; SameSite=Lax"));
    $_COOKIE['theme'] = $theme;
    $html = $portal->handle('GET', '/login')['body'];
    check("choix $theme rendu dès le HTML", str_contains($html, "data-theme=\"$theme\"")
        && str_contains($html, "value=\"$theme\" selected"));
}
$_COOKIE['theme'] = '"><script>';
check('cookie invalide ignoré', str_contains($portal->handle('GET', '/login')['body'], 'data-theme="auto"'));
unset($_COOKIE['theme']);
check('préférence protégée contre le CSRF', $portal->handle('POST', '/theme', [], ['theme' => 'dark'])['status'] === 403);
check('préférence invalide refusée', $portal->handle('POST', '/theme', [], ['_csrf' => $session->csrfToken(), 'theme' => 'invalid'])['status'] === 400);
check('méthode de préférence invalide refusée', $portal->handle('GET', '/theme')['status'] === 405);
foreach (['//example.com', '/\\example.com', "/\r\nLocation: https://example.com"] as $back) {
    $response = $portal->handle('POST', '/theme', [], ['_csrf' => $session->csrfToken(), 'theme' => 'dark', 'back' => $back]);
    check('retour externe ou malformé refusé', $response['headers']['Location'] === '/');
}
$_SERVER['HTTPS'] = 'on';
$response = $portal->handle('POST', '/theme', [], ['_csrf' => $session->csrfToken(), 'theme' => 'dark']);
check('cookie sécurisé en HTTPS', str_contains($response['headers']['Set-Cookie'], '; Secure'));
unset($_SERVER['HTTPS']);
check('liste par défaut exclut les tâches terminées', str_contains($default, '<a href="/tasks/1">À faire</a>') && str_contains($default, '<a href="/tasks/2">En cours</a>') && !str_contains($default, '<a href="/tasks/3">Terminée</a>'));
check('le menu propose les tâches en cours', str_contains($default, 'href="/?status=en_cours">En cours</a>'));
check('navigation active sur les actions', str_contains($default, 'aria-current="page" href="/">Actions</a>'));
check('liste affiche les indicateurs de catégorie, importance et statut', hasIcon($default, 'Pro')
    && hasIcon($default, 'Mineure') && hasIcon($default, 'Critique')
    && hasIcon($default, 'À faire') && hasIcon($default, 'Planifiée') && hasIcon($default, 'En cours')
    && str_contains($default, 'tabindex="0" role="img" aria-label="Pro"'));
check('filtres repliés par défaut et tableau dédié', str_contains($default, '<details class="filter-panel">')
    && str_contains($default, '<summary>Filtres</summary>') && str_contains($default, 'class="task-list task-table"'));
check('liste distingue les échéances dépassées et du jour', str_contains($default, 'class="opt overdue"')
    && str_contains($default, 'class="opt due-today"'));
check('échéances futures, absentes ou terminées restent neutres',
    View::dueDateClass(['status' => 'a_faire', 'due_date' => date('Y-m-d', strtotime('+1 day'))]) === ''
    && View::dueDateClass(['status' => 'a_faire', 'due_date' => null]) === ''
    && View::dueDateClass(['status' => 'terminee', 'due_date' => date('Y-m-d')]) === '');

$inProgress = $portal->handle('GET', '/', ['status' => 'en_cours'])['body'];
check('la liste en cours ne montre que les tâches en cours', str_contains($inProgress, '<a href="/tasks/2">En cours</a>') && !str_contains($inProgress, '<a href="/tasks/1">À faire</a>') && !str_contains($inProgress, '<a href="/tasks/3">Terminée</a>'));
check('navigation active sur les actions en cours', str_contains($inProgress, 'aria-current="page" href="/?status=en_cours">En cours</a>'));
check('filtres actifs dépliés avec leur sélection', str_contains($inProgress, '<details class="filter-panel" open>')
    && str_contains($inProgress, '<option value="en_cours" selected>') && str_contains($inProgress, 'href="/">Réinitialiser</a>'));
check('filtre de catégorie déplié et sélectionné', str_contains($portal->handle('GET', '/', ['category' => 'Perso'])['body'], '<details class="filter-panel" open>')
    && str_contains($portal->handle('GET', '/', ['category' => 'Perso'])['body'], '<option value="Perso" selected>'));

$all = $portal->handle('GET', '/', ['status' => 'all'])['body'];
check('le filtre toutes affiche aussi les tâches terminées', str_contains($all, '<a href="/tasks/1">À faire</a>') && str_contains($all, '<a href="/tasks/2">En cours</a>') && str_contains($all, '<a href="/tasks/3">Terminée</a>'));
check('statut planifié disponible dans le filtre', str_contains($all, '<option value="scheduled"'));
$scheduled = $portal->handle('GET', '/tasks/7')['body'];
check('planification affichée en heure de Paris et dépassée', str_contains($scheduled, '01/01/2020 11:00:00') && str_contains($scheduled, 'créneau dépassé'));
check('détail affiche le formulaire de planification et ses heures locales',
    str_contains($scheduled, 'action="/tasks/7/schedule"')
    && str_contains($scheduled, 'name="scheduled_start"')
    && str_contains($scheduled, 'value="2020-01-01T11:00:00"')
    && str_contains($scheduled, 'step="900"')
    && str_contains($scheduled, 'Aujourd’hui') && str_contains($scheduled, 'Demain')
    && str_contains($scheduled, 'data-date-offset="0" hidden')
    && str_contains($scheduled, 'src="/assets/schedule.js"'));
$durationForm = $portal->handle('GET', '/tasks/4')['body'];
check('formulaire de planification expose la durée estimée pour le calcul de fin',
    str_contains($durationForm, 'data-duration-minutes="90"'));
$defaultForm = $portal->handle('GET', '/tasks/4')['body'];
check('valeurs par défaut utilisent le prochain quart et la durée estimée',
    str_contains($defaultForm, 'name="scheduled_start" step="900" required')
    && str_contains($defaultForm, 'value="2026-11-28T12:15:00"')
    && str_contains($defaultForm, 'value="2026-11-28T13:45:00"'));
$noDurationForm = $portal->handle('GET', '/tasks/11')['body'];
check('valeur par défaut utilise une heure sans durée estimée',
    str_contains($noDurationForm, 'value="2026-11-28T12:15:00"')
    && str_contains($noDurationForm, 'value="2026-11-28T13:15:00"'));
check('tâche déjà planifiée conserve ses bornes proposées',
    str_contains($scheduled, 'value="2020-01-01T11:00:00"')
    && str_contains($scheduled, 'value="2020-01-01T12:00:00"'));
$listWithSchedule = $portal->handle('GET', '/', ['status' => 'all'])['body'];
check('liste affiche la plage de la tâche planifiée',
    str_contains($listWithSchedule, '01/01/2020 11:00:00 – 01/01/2020 12:00:00'));
check('actions planifiées démarrer, terminer et déplanifier', hasIcon($scheduled, 'Démarrer')
    && hasIcon($scheduled, 'Terminer') && hasIcon($scheduled, 'Déplanifier')
    && hasIcon($scheduled, 'Modifier la planification'));
$todo = $portal->handle('GET', '/tasks/1')['body'];
$started = $portal->handle('GET', '/tasks/2')['body'];
$done = $portal->handle('GET', '/tasks/3')['body'];
check('actions historiques pour chaque statut', hasIcon($todo, 'Démarrer') && hasIcon($todo, 'Terminer')
    && hasIcon($started, 'Terminer') && hasIcon($started, 'Abandonner')
    && hasIcon($done, 'Rouvrir') && hasIcon($todo, 'Planifier'));
check('actions de tâche conservent leurs liens et confirmation', hasIcon($todo, 'Modifier') && hasIcon($todo, 'Supprimer')
    && str_contains($todo, 'href="/tasks/1/edit"') && str_contains($todo, 'action="/tasks/1/delete"')
    && str_contains($todo, "return confirm('Supprimer cette tâche ?');")
    && str_contains($todo, 'class="btn-small danger icon-action has-tooltip"'));
check('détail signale les échéances actives mais pas celles des tâches terminées', str_contains($todo, '<dd class="overdue">')
    && str_contains($started, '<dd class="due-today">') && str_contains($done, '<dd class="">')
    && hasIcon($done, 'Terminée'));
$apiError = $api->handle('PATCH', '/api/tasks/3', [], '{"status":"en_cours"}');
$portal->handle('POST', '/tasks/3/status', [], ['_csrf' => $session->csrfToken(), 'status' => 'en_cours']);
$errorPage = $portal->handle('GET', '/tasks/3')['body'];
check('refus de transition identique portail et API', $apiError['status'] === 409
    && str_contains($errorPage, htmlspecialchars($apiError['body']['error']['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));

$matrix = $portal->handle('GET', '/matrix')['body'];
check('la matrice globale est accessible depuis le menu', str_contains($matrix, 'href="/matrix">Matrice globale</a>') && str_contains($matrix, "Matrice d'Eisenhower globale"));
check('navigation active sur la matrice', str_contains($matrix, 'aria-current="page" href="/matrix">Matrice globale</a>'));
check('la matrice globale affiche la durée cumulée', str_contains($matrix, '2 h 30'));
$projectMatrix = $portal->handle('GET', '/projects/1')['body'];
check('la matrice du projet affiche sa durée cumulée', str_contains($projectMatrix, '1 h 30') && !str_contains($projectMatrix, '2 h 30'));
$projectList = $portal->handle('GET', '/projects')['body'];
check('actions et catégorie de projet accessibles', hasIcon($projectList, 'Pro') && hasIcon($projectList, 'Modifier')
    && hasIcon($projectList, 'Supprimer') && hasIcon($projectMatrix, 'Renommer / modifier')
    && str_contains($projectList, "return confirm('Supprimer ce projet ?');"));
$selection = $portal->handle('GET', '/matrix', ['importance' => 'Critique', 'urgency' => 'later'])['body'];
check('la sélection globale agrège les projets et exclut les tâches terminées', str_contains($selection, 'Action Alpha') && str_contains($selection, 'Action Beta') && !str_contains($selection, 'Action terminée'));
check('statuts de la sélection de la matrice accessibles', hasIcon($selection, 'À faire') && hasIcon($selection, 'En cours'));

$postStatus = static fn(int $id, string $status): array => $portal->handle('POST', "/tasks/$id/status", [],
    ['_csrf' => $session->csrfToken(), 'status' => $status]);
$postStatus(1, 'en_cours');
check('portail démarre une tâche à faire', $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'in_progress');
$postStatus(1, 'a_faire');
check('portail abandonne une tâche en cours', $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo');
$postStatus(1, 'terminee');
check('portail termine directement', $pdo->query('SELECT completed_at FROM task WHERE id = 1')->fetchColumn() !== null);
$postStatus(1, 'a_faire');
check('portail rouvre et efface la clôture', $pdo->query('SELECT completed_at FROM task WHERE id = 1')->fetchColumn() === null);
$postStatus(7, 'terminee');
$finished = $pdo->query('SELECT status, completed_at, scheduled_start, scheduled_end FROM task WHERE id = 7')->fetch();
check('portail termine une tâche planifiée et efface la plage', $finished['status'] === 'done'
    && $finished['completed_at'] !== null && $finished['scheduled_start'] === null && $finished['scheduled_end'] === null);
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end) VALUES
    (8, 'À démarrer', 'Pro', 'Mineure', 'scheduled', '2027-01-01T10:00:00Z', '2027-01-01T11:00:00Z'),
    (9, 'À déplanifier', 'Pro', 'Mineure', 'scheduled', '2027-01-01T11:00:00Z', '2027-01-01T12:00:00Z')");
$csrfFailure = $portal->handle('POST', '/tasks/1/schedule', [], [
    'scheduled_start' => '2027-01-03T11:00:00',
    'scheduled_end' => '2027-01-03T12:00:00',
]);
check('formulaire de planification protégé contre le CSRF', $csrfFailure['status'] === 403
    && $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo');
$nonexistent = $portal->handle('POST', '/tasks/1/schedule', [], [
    '_csrf' => $session->csrfToken(),
    'scheduled_start' => '2027-03-28T02:30',
    'scheduled_end' => '2027-03-28T03:30',
]);
check('heure inexistante refusée explicitement', $nonexistent['status'] === 422
    && str_contains($nonexistent['body'], 'Cette heure n’existe pas en Europe/Paris')
    && str_contains($nonexistent['body'], 'aria-describedby="scheduled-start-error"'));
$ambiguous = $portal->handle('POST', '/tasks/1/schedule', [], [
    '_csrf' => $session->csrfToken(),
    'scheduled_start' => '2027-10-31T02:30',
    'scheduled_end' => '2027-10-31T03:30',
]);
check('heure ambiguë refusée explicitement', $ambiguous['status'] === 422
    && str_contains($ambiguous['body'], 'Cette heure est ambiguë en Europe/Paris')
    && $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo');
$apiError = $api->handle('PATCH', '/api/tasks/1', [], '{"status":"scheduled","scheduled_start":"2027-01-01T10:00:00Z","scheduled_end":"2027-01-01T11:00:00Z"}');
$scheduleFailure = $portal->handle('POST', '/tasks/1/schedule', [], [
    '_csrf' => $session->csrfToken(),
    'scheduled_start' => '2027-01-01T11:00:00',
    'scheduled_end' => '2027-01-01T12:00:00',
]);
check('refus de conflit affiche le message API exact et conserve les saisies',
    $apiError['status'] === 422 && $scheduleFailure['status'] === 422
    && str_contains($scheduleFailure['body'], htmlspecialchars($apiError['body']['error']['details']['schedule'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
    && str_contains($scheduleFailure['body'], 'value="2027-01-01T11:00:00"')
    && $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo');
$apiError = $api->handle('PATCH', '/api/tasks/1', [], '{"status":"scheduled","scheduled_start":"2027-01-03T10:00:00Z","scheduled_end":"2027-01-03T10:00:00Z"}');
$scheduleFailure = $portal->handle('POST', '/tasks/1/schedule', [], [
    '_csrf' => $session->csrfToken(),
    'scheduled_start' => '2027-01-03T11:00:00',
    'scheduled_end' => '2027-01-03T11:00:00',
]);
check('refus de plage invalide affiche le message API exact',
    $apiError['status'] === 422 && $scheduleFailure['status'] === 422
    && str_contains($scheduleFailure['body'], htmlspecialchars($apiError['body']['error']['details']['schedule'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
    && $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo');
$scheduleSuccess = $portal->handle('POST', '/tasks/1/schedule', [], [
    '_csrf' => $session->csrfToken(),
    'scheduled_start' => '2027-01-03T11:00:00',
    'scheduled_end' => '2027-01-03T12:00:00',
]);
$scheduledTask = $pdo->query('SELECT status, scheduled_start, scheduled_end FROM task WHERE id = 1')->fetch();
check('portail planifie aux instants locaux saisis', $scheduleSuccess['status'] === 303
    && $scheduledTask['status'] === 'scheduled'
    && $scheduledTask['scheduled_start'] === '2027-01-03T10:00:00Z'
    && $scheduledTask['scheduled_end'] === '2027-01-03T11:00:00Z');
$scheduleDetail = $portal->handle('GET', '/tasks/1')['body'];
$scheduleList = $portal->handle('GET', '/', ['status' => 'all'])['body'];
check('plage créée visible dans le détail et la liste',
    str_contains($scheduleDetail, '03/01/2027 11:00:00 – 03/01/2027 12:00:00')
    && str_contains($scheduleList, '03/01/2027 11:00:00 – 03/01/2027 12:00:00'));
$postStatus(1, 'a_faire');
check('déplanification depuis le portail efface le statut planifié et sa plage',
    $pdo->query('SELECT status FROM task WHERE id = 1')->fetchColumn() === 'todo'
    && $pdo->query('SELECT scheduled_start FROM task WHERE id = 1')->fetchColumn() === null
    && $pdo->query('SELECT scheduled_end FROM task WHERE id = 1')->fetchColumn() === null);
$postStatus(8, 'en_cours');
$started = $pdo->query('SELECT status, scheduled_start, scheduled_end FROM task WHERE id = 8')->fetch();
check('portail démarre une tâche planifiée et efface la plage', $started['status'] === 'in_progress'
    && $started['scheduled_start'] === null && $started['scheduled_end'] === null);
$postStatus(9, 'a_faire');
$unscheduled = $pdo->query('SELECT status, scheduled_start, scheduled_end FROM task WHERE id = 9')->fetch();
check('portail déplanifie et efface la plage', $unscheduled['status'] === 'todo'
    && $unscheduled['scheduled_start'] === null && $unscheduled['scheduled_end'] === null);
$pdo->exec("INSERT INTO task (id, title, category, importance, status, scheduled_start, scheduled_end)
    VALUES (10, 'Dépendante', 'Pro', 'Mineure', 'scheduled', '2027-01-02T10:00:00Z', '2027-01-02T11:00:00Z')");
$pdo->exec('INSERT INTO task_dependency (task_id, required_task_id) VALUES (10, 3)');
$apiError = $api->handle('PATCH', '/api/tasks/3', [], '{"status":"a_faire"}');
$postStatus(3, 'a_faire');
$errorPage = $portal->handle('GET', '/tasks/3')['body'];
check('portail refuse la réouverture d’un prérequis avec le motif commun', $apiError['status'] === 422
    && str_contains($errorPage, htmlspecialchars($apiError['body']['error']['details']['requirements'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
    && $pdo->query('SELECT status FROM task WHERE id = 3')->fetchColumn() === 'done');
$pdo->exec("CREATE TRIGGER reject_next BEFORE INSERT ON task
    WHEN NEW.title = 'Récurrence atomique' AND NEW.due_date = '2026-02-28'
    BEGIN SELECT RAISE(ABORT, 'échec occurrence'); END");
$failed = false;
try {
    $api->handle('POST', '/api/v1/tasks', [], json_encode([
        'title' => 'Récurrence atomique', 'category' => 'Pro', 'status' => 'done',
        'due_date' => '2026-01-31', 'recurrence' => 'mensuelle',
    ]));
} catch (PDOException) {
    $failed = true;
}
check('échec de création de l’occurrence annule aussi la tâche terminée', $failed
    && (int) $pdo->query("SELECT count(*) FROM task WHERE title = 'Récurrence atomique'")->fetchColumn() === 0);

exit($failures === 0 ? 0 : 1);
