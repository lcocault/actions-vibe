<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class Auth
{
    public function __construct(
        private readonly string $bearerToken,
        private readonly string $passwordHash,
        private readonly int $sessionTtl = 1800,
    ) {
        if ($bearerToken === '' || $passwordHash === '' || password_get_info($passwordHash)['algo'] === 0) {
            throw new RuntimeException('Configuration d’authentification invalide.');
        }
    }

    public static function fromConfig(): self
    {
        $token = Config::get('AUTH_BEARER_TOKEN');
        $hash = Config::get('PORTAL_PASSWORD_HASH');
        if ($token === null || trim($token) === '' || $hash === null || trim($hash) === '') {
            throw new RuntimeException('AUTH_BEARER_TOKEN et PORTAL_PASSWORD_HASH sont requis.');
        }
        return new self($token, $hash, (int) (Config::get('SESSION_TTL', '1800') ?? '1800'));
    }

    public function bearerAuthorized(?string $header): bool
    {
        if ($header === null || !preg_match('/\ABearer ([^\s]+)\z/i', $header, $matches)) {
            return false;
        }
        return hash_equals($this->bearerToken, $matches[1]);
    }

    public function passwordMatches(string $password): bool
    {
        return password_verify($password, $this->passwordHash);
    }

    public function sessionTtl(): int
    {
        return $this->sessionTtl > 0 ? $this->sessionTtl : 1800;
    }

    public function canAttempt(string $identity): bool
    {
        $state = $this->rateState($identity);
        return $state['until'] <= time() && $state['failures'] < 5;
    }

    public function recordFailure(string $identity): void
    {
        $state = $this->rateState($identity);
        $state['failures']++;
        if ($state['failures'] >= 5) {
            $state['until'] = time() + 300;
        }
        $this->writeRateState($identity, $state);
    }

    public function clearFailures(string $identity): void
    {
        @unlink($this->rateFile($identity));
    }

    /** @return array{failures:int,until:int} */
    private function rateState(string $identity): array
    {
        $file = $this->rateFile($identity);
        if (!is_file($file) || filemtime($file) < time() - 900) {
            return ['failures' => 0, 'until' => 0];
        }
        $state = json_decode((string) file_get_contents($file), true);
        return is_array($state)
            ? ['failures' => (int) ($state['failures'] ?? 0), 'until' => (int) ($state['until'] ?? 0)]
            : ['failures' => 0, 'until' => 0];
    }

    /** @param array{failures:int,until:int} $state */
    private function writeRateState(string $identity, array $state): void
    {
        $file = $this->rateFile($identity);
        file_put_contents($file, json_encode($state), LOCK_EX);
    }

    private function rateFile(string $identity): string
    {
        return sys_get_temp_dir() . '/actions-vibe-login-' . hash('sha256', $identity);
    }
}
