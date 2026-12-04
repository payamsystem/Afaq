<?php
declare(strict_types=1);

final class Auth
{
    private static ?array $cachedUser = null;
    private static ?int $cachedUserId = null;
    private static bool $checked = false;

    public static function check(): bool
    {
        $rawId = $_SESSION['user_id'] ?? null;
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            return false;
        }

        if (self::$checked && self::$cachedUserId === (int) $id) {
            return self::$cachedUser !== null;
        }

        self::$checked = true;
        self::$cachedUserId = (int) $id;
        self::$cachedUser = null;

        try {
            $user = Database::fetch(
                "SELECT id, username, email, role, is_active
                 FROM users
                 WHERE id = ?
                 LIMIT 1",
                [(int) $id]
            );

            if (!$user || (int) ($user['is_active'] ?? 0) !== 1) {
                unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
                return false;
            }

            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['username'] = (string) $user['username'];
            $_SESSION['role'] = (string) ($user['role'] ?? 'user');
            self::$cachedUser = $user;
            return true;
        } catch (Throwable $exception) {
            error_log('Core authentication validation failed: ' . $exception->getMessage());
            unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
            return false;
        }
    }

    public static function id(): ?int
    {
        return self::check() ? (int) $_SESSION['user_id'] : null;
    }

    public static function user(): ?array
    {
        return self::check() ? self::$cachedUser : null;
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            http_response_code(401);
            exit('ابتدا وارد سامانه شوید.');
        }
    }

    public static function logout(): void
    {
        self::$cachedUser = null;
        self::$cachedUserId = null;
        self::$checked = true;
        Session::destroy();
    }
}
