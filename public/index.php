<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Api\AgendaApi;
use App\Api\ProjectApi;
use App\Api\ReservedSlotApi;
use App\Api\TaskApi;
use App\Agenda\AgendaRepository;
use App\Agenda\ReservedSlotRepository;
use App\Auth;
use App\Database;
use App\Mcp\McpServer;
use App\Task\DependencyRepository;
use App\Task\ProjectRepository;
use App\Task\TaskRepository;
use App\Web\Portal;
use App\Web\Session;

$auth = Auth::fromConfig();
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/api' || str_starts_with($path, '/api/')) {
    if (!$auth->bearerAuthorized($_SERVER['HTTP_AUTHORIZATION'] ?? null)) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer');
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":{"code":"unauthorized","message":"Authentification requise."}}';
        exit;
    }
    try {
        $pdo = Database::connection();
        $projects = new ProjectRepository($pdo);
        $api = rtrim($path, '/') === '/api/v1/agenda'
            ? new AgendaApi(new AgendaRepository($pdo))
            : (str_starts_with($path . '/', '/api/v1/reserved-slots')
            ? new ReservedSlotApi(new ReservedSlotRepository($pdo))
            : (str_starts_with($path . '/', '/api/projects/')
                ? new ProjectApi($projects)
                : new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects)));
        $response = $api->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, (string) file_get_contents('php://input'));
    } catch (Throwable $e) {
        error_log((string) $e);
        $response = ['status' => 500, 'headers' => [], 'body' => ['error' => ['code' => 'server_error', 'message' => 'Erreur interne.']]];
    }
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) {
        header("$name: $value");
    }
    if ($response['body'] !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    exit;
}

if ($path === '/mcp' || $path === '/mcp/') {
    if (!$auth->bearerAuthorized($_SERVER['HTTP_AUTHORIZATION'] ?? null)) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer');
        header('Content-Type: application/json; charset=utf-8');
        echo '{"jsonrpc":"2.0","id":null,"error":{"code":-32001,"message":"Authentification requise."}}';
        exit;
    }
    try {
        $pdo = Database::connection();
        $projects = new ProjectRepository($pdo);
        $mcp = new McpServer(
            new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
            new ProjectApi($projects),
            new ReservedSlotApi(new ReservedSlotRepository($pdo)),
            new AgendaApi(new AgendaRepository($pdo)),
        );
        $response = $mcp->handle($_SERVER['REQUEST_METHOD'] ?? 'POST', (string) file_get_contents('php://input'));
    } catch (Throwable $e) {
        error_log((string) $e);
        $response = [
            'status' => 500,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Erreur interne."}}',
        ];
    }
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) {
        header("$name: $value");
    }
    if ($response['body'] !== null) {
        echo $response['body'];
    }
    exit;
}

// Portail web (pages HTML, sessions et jetons CSRF).
$pdo = Database::connection();
$projects = new ProjectRepository($pdo);
$portal = new Portal(
    new TaskApi(new TaskRepository($pdo), new DependencyRepository($pdo), $projects),
    new ProjectApi($projects),
    new Session($auth->sessionTtl()),
    new AgendaRepository($pdo),
    $auth,
);
$response = $portal->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, $_POST);
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header("$name: $value");
}
header('Content-Type: text/html; charset=utf-8');
echo $response['body'];
