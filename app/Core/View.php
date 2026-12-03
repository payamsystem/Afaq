<?php
declare(strict_types=1);

final class View
{
    public static function render(
        string $view,
        array $data = []
    ): void {
        $basePath = APP_ROOT . '/resources/views/';
        $file = realpath($basePath . $view . '.php');
        $base = realpath($basePath);

        if (
            $file === false ||
            $base === false ||
            !str_starts_with($file, $base . DIRECTORY_SEPARATOR)
        ) {
            http_response_code(404);
            exit('قالب موردنظر پیدا نشد.');
        }

        extract($data, EXTR_SKIP);
        require $file;
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
