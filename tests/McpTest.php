<?php

declare(strict_types=1);

// Test d'intégration de l'interface MCP : nécessite l'application et PostgreSQL en marche.
// php tests/McpTest.php [URL de base, défaut http://localhost:8080]
// Ex. : docker compose exec app php tests/McpTest.php http://localhost

$base = rtrim($argv[1] ?? 'http://localhost:8080', '/');
$token = getenv('AUTH_BEARER_TOKEN') ?: 'test-token';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

/** @return array{0:int,1:mixed} statut HTTP, corps JSON décodé (null si vide) */
function post(mixed $body, ?string $raw = null, string $method = 'POST'): array
{
    global $base, $token;
    $authorization = 'Bear' . 'er ' . $token;
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\nAuthorization: $authorization\r\nAccept: application/json, text/event-stream\r\n",
        'content' => $raw ?? json_encode($body),
        'ignore_errors' => true,
    ]]);
    $text = file_get_contents($base . '/mcp', false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $text === '' || $text === false ? null : json_decode($text, true)];
}

/** @return array{0:bool,1:mixed} isError, contenu JSON décodé de l'outil */
function tool(string $name, array $args = []): array
{
    static $n = 100;
    [, $r] = post(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $args]]);
    $res = $r['result'] ?? [];
    return [(bool) ($res['isError'] ?? true), json_decode($res['content'][0]['text'] ?? 'null', true)];
}

function postWithoutAuthentication(): array
{
    global $base;
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => '{}', 'ignore_errors' => true]]);
    $text = file_get_contents($base . '/mcp', false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $text === '' || $text === false ? null : json_decode($text, true)];
}

[$s, $r] = postWithoutAuthentication();
check('MCP sans jeton -> 401', $s === 401 && ($r['error']['code'] ?? 0) === -32001);
$ctx = stream_context_create(['http' => [
    'method' => 'POST',
    'header' => 'Authorization: ' . 'Bear' . 'er invalid-token' . "\r\n",
    'content' => '{}',
    'ignore_errors' => true,
]]);
$text = file_get_contents($base . '/mcp', false, $ctx);
preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
check('MCP avec jeton invalide -> 401', (int) ($m[1] ?? 0) === 401);

[$s, $r] = post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]]);
check('initialize négocie la version et déclare les outils', $s === 200 && $r['id'] === 1 && $r['result']['protocolVersion'] === '2025-03-26' && isset($r['result']['capabilities']['tools']));
[$s, $r] = post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
check('notification -> 202 sans corps', $s === 202 && $r === null);
[$s, $r] = post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
check('ping', $s === 200 && $r['id'] === 2 && array_key_exists('result', $r));
[$s, $r] = post(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
$names = array_column($r['result']['tools'] ?? [], 'name');
sort($names);
check('tools/list : outils tâches, projets et créneaux avec schémas', $s === 200
    && $names === ['create_project', 'create_task', 'delete_project', 'delete_reserved_slot', 'delete_task', 'get_project', 'get_task', 'import_reserved_slots', 'list_projects', 'list_reserved_slots', 'list_tasks', 'read_agenda', 'update_project', 'update_task', 'upsert_reserved_slot']
    && count(array_filter($r['result']['tools'], static fn(array $t): bool => in_array($t['name'], ['upsert_reserved_slot', 'import_reserved_slots', 'list_reserved_slots', 'delete_reserved_slot', 'read_agenda'], true) && isset($t['inputSchema']['properties']))) === 5);
[$s, $r] = post(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'inconnue']);
check('méthode inconnue -> -32601', $r['error']['code'] === -32601);
[$s, $r] = post(null, '{pas du json');
check('JSON invalide -> -32700', $s === 400 && $r['error']['code'] === -32700);
[$s, $r] = post([['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']]);
check('lot : une réponse pour la seule requête', $s === 200 && count($r) === 1 && $r[0]['id'] === 5);
[$s] = post(null, '', 'GET');
check('GET -> 405', $s === 405);

[$err, $a] = tool('create_task', ['title' => 'Prérequis MCP', 'category' => 'Pro']);
$a = $a['data']['id'] ?? 0;
check('create_task', !$err && $a > 0);
[$err, $b] = tool('create_task', ['title' => 'Principale MCP', 'category' => 'Perso', 'due_date' => '2026-01-31', 'recurrence' => 'mensuelle', 'requirements' => [$a]]);
$t = $b['data']['id'] ?? 0;
check('create_task avec prérequis', !$err && ($b['data']['requirements'][0]['id'] ?? 0) === $a);
[$err, $b] = tool('create_task', ['title' => '', 'category' => 'X']);
check('create_task invalide -> isError + détails', $err && isset($b['error']['details']['title'], $b['error']['details']['category']));

$slotId = 'mcp-test-' . bin2hex(random_bytes(4));
$slot = [
    'title' => 'Réunion MCP test',
    'starts_at' => '2026-11-28T09:00:00Z',
    'ends_at' => '2026-11-28T10:00:00Z',
    'category' => 'Perso',
    'external_id' => $slotId,
];
[$err, $b] = tool('upsert_reserved_slot', $slot);
check('upsert_reserved_slot', !$err && $b['outcome'] === 'created' && $b['data']['external_id'] === $slotId);
[$err, $b] = tool('import_reserved_slots', ['items' => [
    array_replace($slot, ['external_id' => $slotId . '-valid']),
    array_replace($slot, ['external_id' => $slotId . '-invalid', 'ends_at' => 'invalid']),
]]);
check('import_reserved_slots traite chaque élément', !$err
    && array_column($b['data'], 'status') === ['created', 'rejected']
    && isset($b['data'][1]['error']['details']['ends_at']));
[$err, $b] = tool('list_reserved_slots', ['start' => '2026-11-28T00:00:00Z', 'end' => '2026-11-29T00:00:00Z', 'category' => 'Perso']);
check('list_reserved_slots filtre période et catégorie', !$err && in_array($slotId, array_column($b['data'], 'external_id'), true));
[$err, $b] = tool('read_agenda', ['start' => '2026-11-28T00:00:00Z', 'end' => '2026-11-29T00:00:00Z', 'category' => 'Perso']);
check('read_agenda renvoie le créneau dans le résultat consolidé', !$err
    && in_array($slotId, array_column($b['data'], 'external_id'), true)
    && ($b['limit_days'] ?? null) === 31);
[$err, $b] = tool('delete_reserved_slot', ['category' => 'Perso', 'external_id' => $slotId]);
check('delete_reserved_slot', !$err && $b['data']['deleted'] === true && $b['data']['external_id'] === $slotId);
tool('delete_reserved_slot', ['category' => 'Perso', 'external_id' => $slotId . '-valid']);

[$err, $b] = tool('list_tasks', ['category' => 'Perso']);
check('list_tasks filtré', !$err && in_array($t, array_column($b['data'], 'id'), true));
[$err] = tool('list_tasks', ['status' => 'bof']);
check('list_tasks filtre invalide -> isError', $err);
[$err, $b] = tool('get_task', ['id' => $t]);
check('get_task', !$err && $b['data']['title'] === 'Principale MCP');
[$err, $b] = tool('get_task', ['id' => 999999]);
check('get_task inconnu -> isError not_found', $err && $b['error']['code'] === 'not_found');
[$err] = tool('get_task');
check('get_task sans id -> isError', $err);

[$err, $b] = tool('update_task', ['id' => $t, 'description' => 'Détail']);
check('update_task partiel', !$err && $b['data']['description'] === 'Détail' && $b['data']['title'] === 'Principale MCP');
[$err, $b] = tool('update_task', ['id' => $a, 'requirements' => [$t]]);
check('update_task cycle -> isError dependency_cycle', $err && $b['error']['code'] === 'dependency_cycle');
[$err, $b] = tool('update_task', ['id' => $t, 'status' => 'en_cours']);
check('MCP démarre directement', !$err && $b['data']['status'] === 'en_cours');
[$err, $b] = tool('update_task', ['id' => $t, 'status' => 'a_faire']);
check('MCP abandonne', !$err && $b['data']['status'] === 'a_faire');
tool('update_task', ['id' => $t, 'requirements' => []]);
[$err, $b] = tool('update_task', ['id' => $t, 'status' => 'scheduled', 'scheduled_start' => '2091-01-01T10:00:00+01:00', 'scheduled_end' => '2091-01-01T11:00:00+01:00']);
check('MCP planifie et expose les bornes UTC', !$err && $b['data']['status'] === 'scheduled' && $b['data']['scheduled_start'] === '2091-01-01T09:00:00Z' && $b['data']['overdue'] === false);
[$err, $b] = tool('update_task', ['id' => $t, 'status' => 'en_cours']);
check('MCP démarre et efface les bornes', !$err && $b['data']['status'] === 'en_cours' && $b['data']['scheduled_end'] === null);
[$err, $b] = tool('update_task', ['id' => $t, 'status' => 'terminee']);
$next = $b['next_occurrence']['id'] ?? 0;
check('update_task clôture périodique -> occurrence suivante', !$err && ($b['next_occurrence']['due_date'] ?? '') === '2026-02-28');

[$s, $r] = post(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => new stdClass()]]);
check('outil inconnu -> erreur JSON-RPC -32602', $r['error']['code'] === -32602);

[$err, $b] = tool('delete_task', ['id' => $a]);
check('delete_task', !$err && $b['data']['deleted'] === true);
[$err] = tool('delete_task', ['id' => $a]);
check('delete_task inconnu -> isError', $err);
tool('delete_task', ['id' => $t]);
tool('delete_task', ['id' => $next]);
exit($failures > 0 ? 1 : 0);
