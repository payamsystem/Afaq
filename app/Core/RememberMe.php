<?php
declare(strict_types=1);

/**
 * Secure persistent login tokens.
 *
 * Only SHA-256 hashes are stored in user_sessions. The browser receives a
 * random 256-bit token in an HttpOnly, SameSite=Lax cookie.
 */
final class RememberMe
{
    private const COOKIE_NAME = 'afaq_remember';
    private const LIFETIME = 2592000; // 30 days

    public static function issue(int $userId): bool
    {
        global $pdo;

        if ($userId < 1) {
            return false;
        }

        self::revokeCurrent();

        try {
            $token = bin2hex(random_bytes(32));
            $expiresAt = gmdate('Y-m-d H:i:s', time() + self::LIFETIME);
            $stmt = $pdo->prepare(
                "INSERT INTO user_sessions
                    (user_id, session_token_hash, session_name, ip_address,
                     user_agent, last_activity_at, expires_at)
                 VALUES (?, ?, 'remember_me', ?, ?, UTC_TIMESTAMP(), ?)"
            );
            $stmt->execute([
                $userId,
                hash('sha256', $token),
                self::clientIp(),
                self::userAgent(),
                $expiresAt,
            ]);

            self::setCookie($token, time() + self::LIFETIME);
            return true;
        } catch (Throwable $exception) {
            error_log('Remember-me token creation failed: ' . $exception->getMessage());
            self::clearCookie();
            return false;
        }
    }

    /**
     * Restore an authenticated session from a valid persistent token.
     * The validator is rotated atomically on every successful restoration.
     */
    public static function restore(): bool
    {
        global $pdo;

        if (!empty($_SESSION['user_id'])) {
            return false;
        }

        $token = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
            if (isset($_COOKIE[self::COOKIE_NAME])) {
                self::clearCookie();
            }
            return false;
        }

        $tokenHash = hash('sha256', $token);

        try {
            $stmt = $pdo->prepare(
                "SELECT s.id AS session_id, s.user_id,
                        u.username, u.role, u.language, u.is_active
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.session_token_hash = ?
                   AND s.session_name = 'remember_me'
                   AND s.revoked_at IS NULL
                   AND s.expires_at > UTC_TIMESTAMP()
                 LIMIT 1"
            );
            $stmt->execute([$tokenHash]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                self::clearCookie();
                return false;
            }

            if ((int) ($record['is_active'] ?? 0) !== 1) {
                $revoke = $pdo->prepare(
                    "UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP()
                     WHERE id = ? AND session_name = 'remember_me' AND revoked_at IS NULL"
                );
                $revoke->execute([(int) $record['session_id']]);
                self::clearCookie();
                return false;
            }

            $replacement = bin2hex(random_bytes(32));
            $update = $pdo->prepare(
                "UPDATE user_sessions
                 SET session_token_hash = ?,
                     last_activity_at = UTC_TIMESTAMP(),
                     expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)
                 WHERE id = ?
                   AND session_token_hash = ?
                   AND session_name = 'remember_me'
                   AND revoked_at IS NULL
                   AND expires_at > UTC_TIMESTAMP()"
            );
            $update->execute([
                hash('sha256', $replacement),
                (int) $record['session_id'],
                $tokenHash,
            ]);

            if ($update->rowCount() !== 1) {
                // Another parallel request may already have rotated this token.
                // Do not clear the browser cookie: the winning response will set
                // the replacement token.
                return false;
            }

            if (!session_regenerate_id(true)) {
                $revoke = $pdo->prepare(
                    "UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP()
                     WHERE id = ? AND session_token_hash = ?
                       AND session_name = 'remember_me' AND revoked_at IS NULL"
                );
                $revoke->execute([
                    (int) $record['session_id'],
                    hash('sha256', $replacement),
                ]);
                self::clearCookie();
                return false;
            }

            $_SESSION['user_id'] = (int) $record['user_id'];
            $_SESSION['username'] = (string) $record['username'];
            $_SESSION['role'] = (string) ($record['role'] ?? 'user');
            $_SESSION['user_lang'] = (string) ($record['language'] ?? 'fa');
            $_SESSION['lang'] = (string) ($record['language'] ?? 'fa');
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            self::setCookie($replacement, time() + self::LIFETIME);
            return true;
        } catch (Throwable $exception) {
            error_log('Remember-me restoration failed: ' . $exception->getMessage());
            self::clearCookie();
            return false;
        }
    }

    public static function revokeCurrent(): void
    {
        global $pdo;

        $token = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (is_string($token) && preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
            try {
                $stmt = $pdo->prepare(
                    "UPDATE user_sessions
                     SET revoked_at = UTC_TIMESTAMP()
                     WHERE session_token_hash = ?
                       AND session_name = 'remember_me' AND revoked_at IS NULL"
                );
                $stmt->execute([hash('sha256', $token)]);
            } catch (Throwable $exception) {
                error_log('Remember-me token revocation failed: ' . $exception->getMessage());
            }
        }

        self::clearCookie();
    }

    public static function revokeAll(int $userId): void
    {
        global $pdo;

        if ($userId < 1) {
            return;
        }

        $stmt = $pdo->prepare(
            "UPDATE user_sessions
             SET revoked_at = UTC_TIMESTAMP()
             WHERE user_id = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$userId]);

        $currentToken = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (is_string($currentToken) && preg_match('/\A[a-f0-9]{64}\z/i', $currentToken)) {
            $lookup = $pdo->prepare(
                "SELECT user_id FROM user_sessions
                 WHERE session_token_hash = ? LIMIT 1"
            );
            $lookup->execute([hash('sha256', $currentToken)]);
            if ((int) $lookup->fetchColumn() === $userId) {
                self::clearCookie();
            }
        }
    }

    private static function setCookie(string $token, int $expires): void
    {
        setcookie(self::COOKIE_NAME, $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => self::isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(): void
    {
        setcookie(self::COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => self::isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    private static function isSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) === '443');
    }

    private static function clientIp(): ?string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function userAgent(): ?string
    {
        $agent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        return $agent === '' ? null : substr($agent, 0, 500);
    }
}
