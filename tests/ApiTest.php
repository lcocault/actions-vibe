<?php

declare(strict_types=1);

// Test d'intégration de l'API : nécessite l'application et PostgreSQL en marche.
// php tests/ApiTest.php [URL de base, défaut http://localhost:8080]
// Ex. : docker compose exec app php tests/ApiTest.php http://localhost

$base = rtrim($argv[1] ?? 'http://localhost:8080', '/');
$token = getenv('AUTH_BEARER_TOKEN') ?: 'test-token';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

/** @return array{0:int,1:?array<string,mixed>,2:array<string,string>} statut, corps JSON, en-têtes */
function call(string $method, string $path, mixed $body = null, ?string $raw = null): array
{
    global $base, $token;
    $authorization = 'Bear' . 'er ' . $token;
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\nAuthorization: $authorization\r\n",
        'content' => $raw ?? ($body === null ? '' : json_encode($body)),
        'ignore_errors' => true,
    ]]);
    $text = file_get_contents($base . $path, false, $ctx);
    $headers = [];
    foreach ($http_response_header ?? [] as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower($k)] = trim($v);
        }
    }
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $text === '' || $text === false ? null : json_decode($text, true), $headers];
}

function callWithoutAuthentication(string $path = '/api/tasks'): array
{
    global $base;
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true]]);
    $text = file_get_contents($base . $path, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $text === '' || $text === false ? null : json_decode($text, true)];
}

/** @return array{0:bool,1:array<string,mixed>} */
function mcpTool(string $name, array $arguments): array
{
    [, $response] = call('POST', '/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $name, 'arguments' => $arguments],
    ]);
    $result = $response['result'] ?? [];
    return [(bool) ($result['isError'] ?? true), json_decode($result['content'][0]['text'] ?? '{}', true)];
}

[$s, $b] = callWithoutAuthentication();
check('API sans jeton -> 401', $s === 401 && ($b['error']['code'] ?? '') === 'unauthorized');
[$s, $b] = callWithoutAuthentication('/api/v1/reserved-slots?start=2026-11-28T00%3A00%3A00Z&end=2026-11-29T00%3A00%3A00Z');
check('créneaux REST sans jeton -> 401', $s === 401 && ($b['error']['code'] ?? '') === 'unauthorized');
$ctx = stream_context_create(['http' => [
    'method' => 'GET',
    'header' => 'Authorization: ' . 'Bear' . 'er invalid-token',
    'ignore_errors' => true,
]]);
$text = file_get_contents($base . '/api/v1/reserved-slots?start=2026-11-28T00%3A00%3A00Z&end=2026-11-29T00%3A00%3A00Z', false, $ctx);
preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
check('créneaux REST avec jeton invalide -> 401', (int) ($m[1] ?? 0) === 401);

$slotId = 'api-test-' . bin2hex(random_bytes(4));
$slot = [
    'title' => 'Réunion API test',
    'starts_at' => '2026-11-28T09:00:00Z',
    'ends_at' => '2026-11-28T10:00:00Z',
    'category' => 'Pro',
    'external_id' => $slotId,
];
[$s, $b, $h] = call('POST', '/api/v1/reserved-slots', $slot);
check('upsert de créneau REST (201, outcome et Location)', $s === 201
    && $b['outcome'] === 'created'
    && $b['data']['external_id'] === $slotId
    && ($h['location'] ?? '') === '/api/v1/reserved-slots/Pro/' . rawurlencode($slotId));
[$s, $b] = call('POST', '/api/v1/reserved-slots/batch', ['items' => [
    array_replace($slot, ['external_id' => $slotId . '-valid']),
    array_replace($slot, ['external_id' => $slotId . '-invalid', 'ends_at' => 'invalid']),
]]);
check('import REST conserve les éléments valides du lot', $s === 200
    && array_column($b['data'], 'status') === ['created', 'rejected']
    && isset($b['data'][1]['error']['details']['ends_at']));
[$s, $b] = call('GET', '/api/v1/reserved-slots?start=2026-11-28T00%3A00%3A00Z&end=2026-11-29T00%3A00%3A00Z&category=Pro');
check('liste REST filtrée par période et catégorie', $s === 200
    && in_array($slotId, array_column($b['data'], 'external_id'), true));
[$s] = call('DELETE', '/api/v1/reserved-slots/Pro/' . rawurlencode($slotId));
check('suppression unitaire REST', $s === 204);
call('DELETE', '/api/v1/reserved-slots/Pro/' . rawurlencode($slotId . '-valid'));

[$s, $b, $h] = call('POST', '/api/tasks', ['title' => 'Prérequis', 'category' => 'Pro']);
$a = $b['data']['id'] ?? 0;
check('POST crée (201, Location)', $s === 201 && ($h['location'] ?? '') === "/api/tasks/$a" && $b['data']['status'] === 'a_faire');
check('importance par défaut : Mineure', ($b['data']['importance'] ?? '') === 'Mineure');
[$s, $b] = call('POST', '/api/v1/tasks', ['title' => 'Créée terminée', 'category' => 'Pro',
    'status' => 'done', 'due_date' => '2026-01-31', 'recurrence' => 'mensuelle']);
check('POST terminé périodique crée une occurrence', $s === 201 && $b['data']['status'] === 'done'
    && $b['data']['completed_at'] !== null && ($b['next_occurrence']['status'] ?? '') === 'todo'
    && ($b['next_occurrence']['due_date'] ?? '') === '2026-02-28');
call('DELETE', '/api/v1/tasks/' . ($b['next_occurrence']['id'] ?? 0));
call('DELETE', '/api/v1/tasks/' . ($b['data']['id'] ?? 0));
[$s, $b] = call('POST', '/api/tasks', ['title' => 'Créée terminée sans récurrence', 'category' => 'Pro', 'status' => 'terminee']);
check('POST terminé non périodique ne crée pas d’occurrence', $s === 201 && $b['data']['status'] === 'terminee'
    && $b['data']['completed_at'] !== null && !isset($b['next_occurrence']));
call('DELETE', '/api/tasks/' . ($b['data']['id'] ?? 0));
[$s, $b] = call('POST', '/api/tasks', ['title' => 'Urgente', 'category' => 'Pro', 'importance' => 'Critique']);
check('POST avec importance Critique', $s === 201 && $b['data']['importance'] === 'Critique');
$imp = $b['data']['id'] ?? 0;
[$s, $b] = call('PATCH', "/api/tasks/$imp", ['importance' => 'Majeure']);
check('PATCH importance', $s === 200 && $b['data']['importance'] === 'Majeure');
[$s, $b] = call('PATCH', "/api/tasks/$imp", ['importance' => 'Haute']);
check('importance invalide -> 422', $s === 422 && isset($b['error']['details']['importance']));
call('DELETE', "/api/tasks/$imp");

[$s, $b] = call('POST', '/api/tasks', ['title' => 'Principale', 'category' => 'Perso', 'due_date' => '2026-01-31', 'recurrence' => 'mensuelle', 'requirements' => [$a]]);
$t = $b['data']['id'] ?? 0;
check('POST avec prérequis', $s === 201 && ($b['data']['requirements'][0]['id'] ?? 0) === $a);

[$s, $b] = call('POST', '/api/tasks', ['title' => '', 'category' => 'X']);
check('POST invalide -> 422 par champ', $s === 422 && isset($b['error']['details']['title'], $b['error']['details']['category']));
[$s] = call('POST', '/api/tasks', null, '{pas du json');
check('JSON invalide -> 400', $s === 400);
[$s, $b] = call('POST', '/api/tasks', ['title' => 'x', 'category' => 'Pro', 'requirements' => [999999]]);
check('prérequis inexistant -> 422', $s === 422 && isset($b['error']['details']['requirements']));
[, $b] = call('GET', '/api/tasks?category=Pro');
check('POST en échec n\'a rien créé', count(array_filter($b['data'], fn($x) => $x['title'] === 'x')) === 0);

[$s, $b] = call('GET', "/api/tasks/$t");
check('GET détail avec prérequis historique', $s === 200 && $b['data']['title'] === 'Principale' && $b['data']['requirements'][0]['title'] === 'Prérequis' && $b['data']['requirements'][0]['status'] === 'a_faire');
[$s, $b] = call('GET', "/api/v1/tasks/$t");
check('GET v1 détail avec statut de prérequis canonique', $s === 200 && $b['data']['status'] === 'todo' && $b['data']['requirements'][0]['status'] === 'todo');
[$s, $b] = call('GET', '/api/v1/tasks?status=todo');
check('filtre v1 canonique', $s === 200 && in_array($t, array_column($b['data'], 'id'), true));
[$s] = call('GET', '/api/tasks/999999');
check('GET inconnu -> 404', $s === 404);
[$s] = call('GET', '/api/tasks/abc');
check('GET id non numérique -> 404', $s === 404);

[$s, $b] = call('GET', '/api/tasks?category=Perso');
$filtered = array_values(array_filter($b['data'], static fn(array $task): bool => $task['id'] === $t));
check('liste filtrée par catégorie', $s === 200 && count($filtered) === 1 && count($filtered[0]['requirements']) === 1
    && count(array_filter($b['data'], static fn(array $task): bool => $task['category'] !== 'Perso')) === 0);
[$s] = call('GET', '/api/tasks?status=nimporte');
check('filtre invalide -> 422', $s === 422);

[$s, $b] = call('PATCH', "/api/tasks/$t", ['description' => 'Détail']);
check('PATCH partiel conserve le reste', $s === 200 && $b['data']['description'] === 'Détail' && $b['data']['title'] === 'Principale' && count($b['data']['requirements']) === 1);
[$s, $b] = call('PUT', "/api/tasks/$t", ['title' => 'Remplacée', 'category' => 'Pro']);
check('PUT remplace (champs omis effacés, prérequis conservés)', $s === 200 && $b['data']['due_date'] === null && $b['data']['recurrence'] === null && count($b['data']['requirements']) === 1);
[$s] = call('PUT', "/api/tasks/$t", ['title' => 'Sans catégorie']);
check('PUT incomplet -> 422', $s === 422);
[$s, $b] = call('PATCH', "/api/tasks/$t", ['requirements' => []]);
check('PATCH requirements=[] retire les prérequis', $s === 200 && $b['data']['requirements'] === []);

[$s, $b] = call('PATCH', "/api/tasks/$a", ['requirements' => [$t]]);
check('cycle évité', $s === 200);
[$s, $b] = call('PATCH', "/api/tasks/$t", ['requirements' => [$a]]);
check('cycle refusé -> 409', $s === 409 && $b['error']['code'] === 'dependency_cycle');
call('PATCH', "/api/tasks/$a", ['requirements' => []]);

[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'en_cours']);
check('démarrage direct historique', $s === 200 && $b['data']['status'] === 'en_cours');
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'a_faire']);
check('abandon historique', $s === 200 && $b['data']['status'] === 'a_faire');
[$s, $b] = call('PATCH', "/api/v1/tasks/$t", ['status' => 'scheduled', 'scheduled_start' => '2090-01-01T09:00:00Z', 'scheduled_end' => '2090-01-01T09:00:00Z']);
check('planification avec fin non postérieure refusée', $s === 422 && isset($b['error']['details']['schedule']));
[$s, $b] = call('PATCH', "/api/v1/tasks/$t", ['status' => 'scheduled', 'scheduled_start' => '2090-01-01T09:00:00+01:00', 'scheduled_end' => '2090-01-01T09:00:30+01:00']);
check('planification v1 normalisée UTC sans projet', $s === 200 && $b['data']['status'] === 'scheduled'
    && $b['data']['scheduled_start'] === '2090-01-01T08:00:00Z' && $b['data']['scheduled_end'] === '2090-01-01T08:00:30Z' && $b['data']['overdue'] === false);
[$s, $b] = call('POST', '/api/tasks', ['title' => 'Conflit interface', 'category' => 'Pro']);
$conflictTask = $b['data']['id'] ?? 0;
$conflictInput = ['status' => 'scheduled', 'scheduled_start' => '2090-01-01T08:00:00Z', 'scheduled_end' => '2090-01-01T08:00:30Z'];
[$s, $restError] = call('PATCH', "/api/tasks/$conflictTask", $conflictInput);
[$err, $mcpError] = mcpTool('update_task', ['id' => $conflictTask] + $conflictInput);
check('refus conflit tâche identique REST et MCP', $s === 422 && $err && $restError['error'] === $mcpError['error']
    && str_contains($restError['error']['details']['schedule'] ?? '', 'Remplacée'));
$conflictSlot = 'api-cross-' . bin2hex(random_bytes(4));
call('POST', '/api/v1/reserved-slots', ['title' => 'Réunion conflit interface', 'category' => 'Perso',
    'external_id' => $conflictSlot, 'starts_at' => '2090-01-01T11:00:00Z', 'ends_at' => '2090-01-01T12:00:00Z']);
$conflictInput['scheduled_start'] = '2090-01-01T11:00:00Z';
$conflictInput['scheduled_end'] = '2090-01-01T12:00:00Z';
[$s, $restError] = call('PATCH', "/api/tasks/$conflictTask", $conflictInput);
[$err, $mcpError] = mcpTool('update_task', ['id' => $conflictTask] + $conflictInput);
check('refus conflit réunion identique REST et MCP', $s === 422 && $err && $restError['error'] === $mcpError['error']
    && str_contains($restError['error']['details']['schedule'] ?? '', 'Réunion conflit interface'));
call('DELETE', '/api/v1/reserved-slots/Perso/' . rawurlencode($conflictSlot));
call('DELETE', "/api/tasks/$conflictTask");
[$s, $b] = call('GET', "/api/v1/tasks/$t");
check('lecture v1 et prérequis utilisent statuts canoniques', $s === 200 && $b['data']['status'] === 'scheduled');
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'a_faire']);
check('déplanification efface la plage', $s === 200 && $b['data']['status'] === 'a_faire' && $b['data']['scheduled_start'] === null && $b['data']['scheduled_end'] === null);
call('PATCH', "/api/tasks/$t", ['status' => 'scheduled', 'scheduled_start' => '2090-01-01T08:00:00Z', 'scheduled_end' => '2090-01-01T09:00:00Z']);
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'en_cours']);
check('transition en cours', $s === 200 && $b['data']['status'] === 'en_cours');
check('démarrage efface la plage', $b['data']['scheduled_start'] === null && $b['data']['scheduled_end'] === null);
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'bof']);
check('statut invalide -> 422', $s === 422);

call('PATCH', "/api/tasks/$t", ['due_date' => '2026-01-31', 'recurrence' => 'mensuelle']);
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'terminee']);
check('clôture périodique crée l\'occurrence suivante',
    $s === 200 && $b['data']['completed_at'] !== null
    && ($b['next_occurrence']['due_date'] ?? '') === '2026-02-28' && $b['next_occurrence']['status'] === 'a_faire');
$next = $b['next_occurrence']['id'] ?? 0;
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'en_cours']);
check('transition interdite -> 409', $s === 409 && $b['error']['code'] === 'invalid_transition');
[$s, $b] = call('PATCH', "/api/tasks/$t", ['status' => 'a_faire']);
check('réouverture historique efface la clôture', $s === 200 && $b['data']['status'] === 'a_faire' && $b['data']['completed_at'] === null);

[$s, $b] = call('POST', '/api/tasks', ['title' => 'Clôture planifiée', 'category' => 'Pro',
    'due_date' => '2026-01-31', 'recurrence' => 'mensuelle']);
$scheduledRecurring = $b['data']['id'] ?? 0;
call('PATCH', "/api/tasks/$scheduledRecurring", ['status' => 'scheduled', 'scheduled_start' => '2092-01-01T08:00:00Z', 'scheduled_end' => '2092-01-01T09:00:00Z']);
[$s, $b] = call('PATCH', "/api/tasks/$scheduledRecurring", ['status' => 'terminee']);
check('clôture planifiée crée occurrence et efface plage', $s === 200 && $b['data']['completed_at'] !== null
    && $b['data']['scheduled_start'] === null && $b['data']['scheduled_end'] === null
    && ($b['next_occurrence']['due_date'] ?? '') === '2026-02-28');
call('DELETE', '/api/tasks/' . ($b['next_occurrence']['id'] ?? 0));
call('DELETE', "/api/tasks/$scheduledRecurring");

[$s, $b, $h] = call('PUT', '/api/tasks');
check('méthode non permise -> 405 + Allow', $s === 405 && str_contains($h['allow'] ?? '', 'POST'));

[$s, $b] = call('DELETE', "/api/tasks/$a");
check('DELETE -> 204', $s === 204 && $b === null);
[$s] = call('GET', "/api/tasks/$a");
check('tâche supprimée -> 404', $s === 404);
[$s] = call('DELETE', "/api/tasks/$a");
check('DELETE inconnu -> 404', $s === 404);

// Projets : catégorie portée par le projet
$pname = 'Projet test ' . bin2hex(random_bytes(3));
[$s, $b, $h] = call('POST', '/api/projects', ['name' => $pname, 'category' => 'Perso']);
$pid = $b['data']['id'] ?? 0;
check('POST projet (201, Location)', $s === 201 && ($h['location'] ?? '') === "/api/projects/$pid" && $b['data']['task_count'] === 0);
[$s, $b] = call('POST', '/api/projects', ['name' => $pname, 'category' => 'Pro']);
check('nom de projet en double -> 422', $s === 422 && isset($b['error']['details']['name']));
[$s, $b] = call('POST', '/api/projects', ['name' => '', 'category' => 'X']);
check('projet invalide -> 422', $s === 422 && isset($b['error']['details']['name'], $b['error']['details']['category']));
[$s, $b] = call('GET', '/api/projects?category=Perso');
check('GET projets filtrés', $s === 200 && in_array($pname, array_column($b['data'], 'name'), true));

[$s, $b] = call('POST', '/api/tasks', ['title' => 'Tâche projet', 'project' => $pname]);
$pt = $b['data']['id'] ?? 0;
check('tâche : catégorie déduite du projet', $s === 201 && $b['data']['category'] === 'Perso' && $b['data']['project'] === $pname);
[$s, $b] = call('POST', '/api/tasks', ['title' => 'Conflit', 'category' => 'Pro', 'project' => $pname]);
check('catégorie contredisant le projet -> 422', $s === 422 && isset($b['error']['details']['category']));
[$s, $b] = call('POST', '/api/tasks', ['title' => 'Inconnu', 'category' => 'Pro', 'project' => 'Projet inexistant']);
check('projet inconnu -> 422', $s === 422 && isset($b['error']['details']['project']));

[$s, $b] = call('PATCH', "/api/projects/$pid", ['category' => 'Pro']);
check('changer la catégorie du projet', $s === 200 && $b['data']['category'] === 'Pro' && $b['data']['task_count'] === 1);
[$s, $b] = call('GET', "/api/tasks/$pt");
check('catégorie propagée aux tâches', $b['data']['category'] === 'Pro');
$renamed = $pname . ' bis';
[$s, $b] = call('PATCH', "/api/projects/$pid", ['name' => $renamed]);
[$s, $b] = call('GET', "/api/tasks/$pt");
check('renommage propagé aux tâches', $b['data']['project'] === $renamed);

[$s, $b] = call('DELETE', "/api/projects/$pid");
check('suppression d\'un projet utilisé -> 409', $s === 409 && $b['error']['code'] === 'project_in_use');
call('DELETE', "/api/tasks/$pt");
[$s] = call('DELETE', "/api/projects/$pid");
check('suppression d\'un projet libre -> 204', $s === 204);
[$s] = call('GET', "/api/projects/$pid");
check('projet supprimé -> 404', $s === 404);

call('DELETE', "/api/tasks/$t");
call('DELETE', "/api/tasks/$next");
exit($failures > 0 ? 1 : 0);
