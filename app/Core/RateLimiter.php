<?php
declare(strict_types=1);

final class RateLimiter
{
    public static function tooManyAttempts(
        string $key,
        int $maxAttempts = 5,
        int $decaySeconds = 900
    ): bool {
        $record = Database::fetch(
            "SELECT attempts, locked_until
             FROM login_attempts
             WHERE identifier = ?
             LIMIT 1",
            [$key]
        );

        if (!$record) {
            return false;
        }

        if (
            $record['locked_until'] !== null
            && strtotime($record['locked_until']) > time()
        ) {
            return true;
        }

        return (int) $record['attempts'] >= $maxAttempts;
    }

    public static function hit(
        string $key,
        int $decaySeconds = 900,
        int $maxAttempts = 5
    ): void {
        Database::query(
            "INSERT INTO login_attempts
                (identifier, attempts, locked_until, created_at)
             VALUES (?, 1, NULL, NOW())
             ON DUPLICATE KEY UPDATE
                attempts = IF(
                    locked_until IS NOT NULL AND locked_until <= NOW(),
                    1,
                    attempts + 1
                ),
                locked_until = IF(
                    attempts + 1 >= ?,
                    DATE_ADD(NOW(), INTERVAL ? SECOND),
                    locked_until
                )",
            [$key, $maxAttempts, $decaySeconds]
        );
    }

    public static function clear(string $key): void
    {
        Database::query(
            "DELETE FROM login_attempts WHERE identifier = ?",
            [$key]
        );
    }
}
