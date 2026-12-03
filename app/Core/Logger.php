<?php
declare(strict_types=1);

final class Logger
{
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(
        string $level,
        string $message,
        array $context
    ): void {
        $entry = [
            'time' => date('c'),
            'level' => $level,
            'user_id' => Auth::id(),
            'message' => $message,
            'context' => $context,
        ];

        error_log(
            json_encode(
                $entry,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );
    }
}
