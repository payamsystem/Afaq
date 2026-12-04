<?php
declare(strict_types=1);

/**
 * Login throttling backed by the existing login_attempts audit table.
 *
 * The table stores username/email, IP address, result and attempted_at.
 * Successful rows act as reset markers without deleting the audit history.
 */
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

        if ($usernameOrEmail === '') {
            return false;
        }

        if ($ipAddress === '') {
            // Fail closed when the request has no trustworthy client address.
            return true;
        }

        // Do not lock an account globally: an attacker could otherwise deny service
        // to a victim by repeatedly submitting the victim's email address.
        // حساب را به‌صورت سراسری قفل نکن؛ وگرنه مهاجم می‌تواند دسترسی صاحب حساب را مختل کند.
        if (self::pairFailureCount($usernameOrEmail, $ipAddress, $decaySeconds) >= $maxAttempts) {
            return true;
        }

        // A higher IP-wide ceiling still slows password spraying from one address.
        $ipMaxAttempts = max(20, $maxAttempts * 4);
        return self::failureCount('ip_address', $ipAddress, $decaySeconds) >= $ipMaxAttempts;
    }

    public static function hit(
        string $usernameOrEmail,
        ?string $ipAddress = null,
        int $decaySeconds = self::DEFAULT_DECAY_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS
    ): void {
        $usernameOrEmail = self::normalizeIdentity($usernameOrEmail);
        $ipAddress = self::normalizeIp($ipAddress);

        if ($usernameOrEmail === '') {
            return;
        }

        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);

        Database::query(
            'INSERT INTO login_attempts
                (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
             VALUES (?, ?, 0, ?, ?, NOW())',
            [
                $usernameOrEmail,
                $ipAddress !== '' ? $ipAddress : null,
                'invalid_credentials',
                $userAgent,
            ]
        );
    }

    /**
     * Record a successful authentication as a reset marker.
     * Historical login attempts remain available for security auditing.
     */
    public static function clear(
        string $usernameOrEmail,
        ?string $ipAddress = null
    ): void {
        $usernameOrEmail = self::normalizeIdentity($usernameOrEmail);
        $ipAddress = self::normalizeIp($ipAddress);

        if ($usernameOrEmail === '') {
            return;
        }

        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);

        Database::query(
            'INSERT INTO login_attempts
                (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
             VALUES (?, ?, 1, NULL, ?, NOW())',
            [
                $usernameOrEmail,
                $ipAddress !== '' ? $ipAddress : null,
                $userAgent,
            ]
        );
    }

    private static function pairFailureCount(
        string $usernameOrEmail,
        string $ipAddress,
        int $decaySeconds
    ): int {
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

        return (int) Database::query(
            $sql,
            [$usernameOrEmail, $ipAddress, $usernameOrEmail, $ipAddress]
        )->fetchColumn();
    }

    private static function failureCount(
        string $column,
        string $value,
        int $decaySeconds
    ): int {
        // Column names are selected only from this internal allowlist.
        if (!in_array($column, ['username_or_email', 'ip_address'], true)) {
            throw new InvalidArgumentException('Unsupported rate-limit identity column.');
        }

        $sql = "
            SELECT COUNT(*)
            FROM login_attempts AS attempts
            WHERE attempts.{$column} = ?
              AND attempts.is_successful = 0
              AND attempts.failure_reason = 'invalid_credentials'
              AND attempts.attempted_at >= DATE_SUB(NOW(), INTERVAL {$decaySeconds} SECOND)
              AND attempts.attempted_at > COALESCE(
                  (
                      SELECT MAX(successes.attempted_at)
                      FROM login_attempts AS successes
                      WHERE successes.{$column} = ?
                        AND successes.is_successful = 1
                  ),
                  '1000-01-01 00:00:00'
              )
        ";

        return (int) Database::query($sql, [$value, $value])->fetchColumn();
    }

    private static function normalizeIdentity(string $identity): string
    {
        $identity = trim($identity);

        if (function_exists('mb_substr')) {
            return mb_substr($identity, 0, 190, 'UTF-8');
        }

        return substr($identity, 0, 190);
    }

    private static function normalizeIp(?string $ipAddress): string
    {
        $ipAddress = trim((string) $ipAddress);

        return filter_var($ipAddress, FILTER_VALIDATE_IP) ? $ipAddress : '';
    }
}
