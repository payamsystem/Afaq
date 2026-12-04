<?php
declare(strict_types=1);

final class RateLimiter
{
    private const DEFAULT_MAX_ATTEMPTS = 5;
    private const DEFAULT_DECAY_SECONDS = 900;

    public static function tooManyAttempts(
        string $usernameOrEmail,
        ?string $ipAddress = null,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        int $decaySeconds = self::DEFAULT_DECAY_SECONDS
    ): bool {
        $usernameOrEmail = self::normalizeIdentity($usernameOrEmail);
        $ipAddress = self::normalizeIp($ipAddress);
        $maxAttempts = max(1, min(100, $maxAttempts));
        $decaySeconds = max(60, min(86400, $decaySeconds));

        if ($usernameOrEmail === '') return false;
        if ($ipAddress === '') return true;

        if (self::pairFailureCount($usernameOrEmail, $ipAddress, $decaySeconds) >= $maxAttempts) {
            return true;
        }

        // A successful login to another account must not erase this IP's spray history.
        return self::ipFailureCount($ipAddress, $decaySeconds) >= max(20, $maxAttempts * 4);
    }

    public static function hit(
        string $usernameOrEmail,
        ?string $ipAddress = null,
        int $decaySeconds = self::DEFAULT_DECAY_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS
    ): void {
        $usernameOrEmail = self::normalizeIdentity($usernameOrEmail);
        $ipAddress = self::normalizeIp($ipAddress);
        $decaySeconds = max(60, min(86400, $decaySeconds));
        $maxAttempts = max(1, min(100, $maxAttempts));

        if ($usernameOrEmail === '') return;

        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        Database::query(
            'INSERT INTO login_attempts
                (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
             VALUES (?, ?, 0, ?, ?, NOW())',
            [$usernameOrEmail, $ipAddress !== '' ? $ipAddress : null, 'invalid_credentials', $userAgent]
        );
    }

    public static function clear(string $usernameOrEmail, ?string $ipAddress = null): void
    {
        $usernameOrEmail = self::normalizeIdentity($usernameOrEmail);
        $ipAddress = self::normalizeIp($ipAddress);
        if ($usernameOrEmail === '') return;

        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        Database::query(
            'INSERT INTO login_attempts
                (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
             VALUES (?, ?, 1, NULL, ?, NOW())',
            [$usernameOrEmail, $ipAddress !== '' ? $ipAddress : null, $userAgent]
        );
    }

    private static function pairFailureCount(string $usernameOrEmail, string $ipAddress, int $decaySeconds): int
    {
        $sql = "
            SELECT COUNT(*)
            FROM login_attempts AS attempts
            WHERE attempts.username_or_email = ?
              AND attempts.ip_address = ?
              AND attempts.is_successful = 0
              AND attempts.failure_reason = 'invalid_credentials'
              AND attempts.attempted_at >= DATE_SUB(NOW(), INTERVAL {$decaySeconds} SECOND)
              AND attempts.attempted_at > COALESCE(
                  (
                      SELECT MAX(successes.attempted_at)
                      FROM login_attempts AS successes
                      WHERE successes.username_or_email = ?
                        AND successes.ip_address = ?
                        AND successes.is_successful = 1
                  ),
                  '1000-01-01 00:00:00'
              )
        ";
        return (int) Database::query($sql, [$usernameOrEmail, $ipAddress, $usernameOrEmail, $ipAddress])->fetchColumn();
    }

    private static function ipFailureCount(string $ipAddress, int $decaySeconds): int
    {
        $sql = "
            SELECT COUNT(*)
            FROM login_attempts
            WHERE ip_address = ?
              AND is_successful = 0
              AND failure_reason = 'invalid_credentials'
              AND attempted_at >= DATE_SUB(NOW(), INTERVAL {$decaySeconds} SECOND)
        ";
        return (int) Database::query($sql, [$ipAddress])->fetchColumn();
    }

    private static function normalizeIdentity(string $identity): string
    {
        $identity = trim($identity);
        return function_exists('mb_substr')
            ? mb_substr($identity, 0, 190, 'UTF-8')
            : substr($identity, 0, 190);
    }

    private static function normalizeIp(?string $ipAddress): string
    {
        $ipAddress = trim((string) $ipAddress);
        return filter_var($ipAddress, FILTER_VALIDATE_IP) ? $ipAddress : '';
    }
}
