<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Auth;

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

exit($failures > 0 ? 1 : 0);
