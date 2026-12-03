<?php
declare(strict_types=1);

final class Middleware
{
    public static function auth(): void
    {
        Auth::requireLogin();
    }

    public static function guest(): void
    {
        if (Auth::check()) {
            header('Location: /');
            exit;
        }
    }

    public static function permission(
        string $permission,
        ?int $groupId = null,
        ?int $organizationId = null
    ): void {
        Auth::requireLogin();

        Permission::require(
            $permission,
            $groupId,
            $organizationId
        );
    }

    public static function csrf(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit('متد درخواست مجاز نیست.');
        }

        $token = $_POST['_csrf_token'] ?? null;

        if (!Csrf::verify($token)) {
            http_response_code(419);
            exit('درخواست نامعتبر یا منقضی شده است.');
        }
    }

    public static function requireHttps(): void
    {
        if (
            empty($_SERVER['HTTPS'])
            || $_SERVER['HTTPS'] === 'off'
        ) {
            http_response_code(403);
            exit('ارتباط امن HTTPS الزامی است.');
        }
    }
}
