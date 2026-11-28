<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Auth;
use App\Api\ProjectApi;
use App\Api\TaskApi;
use App\Agenda\AgendaRepository;
use App\Task\DependencyRepository;
use App\Task\ProjectRepository;
use App\Task\TaskRepository;
use App\Web\Portal;
use App\Web\Session;

session_name('actions_vibe_auth_test');
session_start();
$_SESSION = [];
ob_start();

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);
$auth = new Auth('secret-token', $hash, 60);
check('jeton valide', $auth->bearerAuthorized('Bear' . 'er secret-token'));
check('jeton absent ou invalide refusé', !$auth->bearerAuthorized(null) && !$auth->bearerAuthorized('******'));
check('format invalide refusé', !$auth->bearerAuthorized('Bear' . 'er secret-token extra'));
check('mot de passe correct', $auth->passwordMatches('correct horse battery staple'));
check('mot de passe incorrect', !$auth->passwordMatches('wrong'));

$identity = 'auth-test-' . bin2hex(random_bytes(4));
for ($i = 0; $i < 5; $i++) {
    $auth->recordFailure($identity);
}
check('tentatives répétées limitées', !$auth->canAttempt($identity));
$auth->clearFailures($identity);
check('limitation réinitialisable', $auth->canAttempt($identity));

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE task (
    id INTEGER PRIMARY KEY, title TEXT, category TEXT, importance TEXT, due_date TEXT, recurrence TEXT,
    duration_minutes INTEGER, description TEXT, project TEXT, conclusions TEXT, status TEXT, completed_at TEXT,
    scheduled_start TEXT, scheduled_end TEXT
)');
$pdo->exec('CREATE TABLE task_dependency (task_id INTEGER, required_task_id INTEGER)');
$pdo->exec('CREATE TABLE project (id INTEGER PRIMARY KEY, name TEXT, category TEXT, updated_at TEXT)');
$session = new Session(2);
$projects = new ProjectRepository($pdo);
$portal = new Portal(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    $session,
    new AgendaRepository($pdo),
    $auth,
);

$unauthenticated = $portal->handle('GET', '/');
check('portail sans session -> connexion', $unauthenticated['status'] === 303 && $unauthenticated['headers']['Location'] === '/login');
$loginPage = $portal->handle('GET', '/login');
preg_match('/name="_csrf" value="([^"]+)"/', $loginPage['body'], $csrfMatch);
$csrf = $csrfMatch[1] ?? '';
$invalidCsrf = $portal->handle('POST', '/login', [], ['_csrf' => 'invalid', 'password' => 'correct horse battery staple']);
check('connexion sans CSRF valide refusée', $invalidCsrf['status'] === 403);
$login = $portal->handle('POST', '/login', [], ['_csrf' => $csrf, 'password' => 'correct horse battery staple']);
check('connexion valide acceptée', $login['status'] === 303 && $login['headers']['Location'] === '/');
check('portail accessible après connexion', $portal->handle('GET', '/')['status'] === 200);
$_SESSION['authenticated_at'] = time() - 3;
$expired = $portal->handle('GET', '/');
check('session expirée -> connexion', $expired['status'] === 303 && $expired['headers']['Location'] === '/login');
session_destroy();
ob_end_flush();

exit($failures > 0 ? 1 : 0);
