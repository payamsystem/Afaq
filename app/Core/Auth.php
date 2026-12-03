<?php
declare(strict_types=1);

final class Auth
{
    public static function check(): bool
    {
        return isset($_SESSION['user_id'])
            && filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT) !== false;
    }

    public static function id(): ?int
    {
        return self::check() ? (int) $_SESSION['user_id'] : null;
    }

    public static function user(): ?array
    {
        $id = self::id();

        if ($id === null) {
            return null;
        }

        return Database::fetch(
            "SELECT id, username, email
             FROM users
             WHERE id = ?
             LIMIT 1",
            [$id]
        );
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
        Session::destroy();
    }
}