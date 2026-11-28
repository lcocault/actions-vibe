<?php

declare(strict_types=1);

namespace App\Web;

/** Session PHP : authentification, jeton CSRF et messages flash. */
final class Session
{
    public function __construct(private readonly int $ttl = 1800)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => $ttl,
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public function csrfToken(): string
    {
        return (string) $_SESSION['csrf'];
    }

    public function checkCsrf(mixed $token): bool
    {
        return is_string($token) && hash_equals($this->csrfToken(), $token);
    }

    public function authenticated(): bool
    {
        if (!isset($_SESSION['authenticated_at']) || (int) $_SESSION['authenticated_at'] + $this->ttl < time()) {
            unset($_SESSION['authenticated_at']);
            return false;
        }
        return true;
    }

    public function login(): void
    {
        session_regenerate_id(true);
        $_SESSION['authenticated_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], true, true);
        }
        session_destroy();
    }

    /** @param bool $html le message est déjà du HTML sûr (construit avec View::h) */
    public function flash(string $message, string $type = 'ok', bool $html = false): void
    {
        $_SESSION['flashes'][] = ['message' => $message, 'type' => $type, 'html' => $html];
    }

    /** @return list<array{message:string,type:string,html:bool}> */
    public function takeFlashes(): array
    {
        $flashes = $_SESSION['flashes'] ?? [];
        unset($_SESSION['flashes']);
        return $flashes;
    }
}
