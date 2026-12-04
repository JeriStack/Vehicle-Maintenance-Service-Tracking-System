<?php
declare(strict_types=1);

namespace VMS\Security;

use PDO;

/**
 * Class RememberMeService
 *
 * Implements OWASP-aligned persistent login ("Remember Me") using split selector:validator
 * tokens stored as SHA-256 hashes, rolling validator rotation on each session restore,
 * automatic theft/replay revocation, and optional remembered-email login convenience.
 */
class RememberMeService
{
    public const COOKIE_NAME = 'vms_remember';
    public const EMAIL_COOKIE_NAME = 'vms_remember_email';
    public const DEFAULT_TTL_SECONDS = 2592000; // 30 days
    private const RECOGNIZED_ROLES = ['user', 'admin', 'customer'];

    /**
     * Parse and validate the exact format of a selector:validator cookie value.
     *
     * @return array{selector: string, validator: string}|null
     */
    public static function parseCookie(?string $cookieValue): ?array
    {
        if (!is_string($cookieValue) || $cookieValue === '' || !str_contains($cookieValue, ':')) {
            return null;
        }

        $parts = explode(':', $cookieValue);
        if (count($parts) !== 2) {
            return null;
        }

        [$selector, $validator] = $parts;
        if (!preg_match('/^[a-f0-9]{32}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
            return null;
        }

        return [
            'selector'  => $selector,
            'validator' => $validator,
        ];
    }

    /**
     * Issue and persist a fresh selector:validator remember-me token for a user.
     *
     * @return array{selector: string, validator: string, cookie_value: string, expires_at: string, expires_ts: int}
     */
    public static function issueToken(PDO $pdo, int $userId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): array
    {
        $ttl = max(300, $ttlSeconds);
        $selector = bin2hex(random_bytes(16));   // 32 hex chars
        $validator = bin2hex(random_bytes(32));  // 64 hex chars
        $hashedValidator = hash('sha256', $validator);
        $expiresTs = time() + $ttl;
        $expiresAt = date('Y-m-d H:i:s', $expiresTs);

        // Clean up expired tokens for this user
        $cleanup = $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ? AND expires_at < NOW()");
        $cleanup->execute([$userId]);

        $ins = $pdo->prepare("
            INSERT INTO remember_tokens (user_id, selector, hashed_validator, expires_at)
            VALUES (?, ?, ?, ?)
        ");
        $ins->execute([$userId, $selector, $hashedValidator, $expiresAt]);

        return [
            'selector'     => $selector,
            'validator'    => $validator,
            'cookie_value' => $selector . ':' . $validator,
            'expires_at'   => $expiresAt,
            'expires_ts'   => $expiresTs,
        ];
    }

    /**
     * Verify an incoming remember-me cookie, defend against token replay/theft,
     * and rotate the validator on success.
     *
     * @return array{user: array<string, mixed>, new_cookie_value: string, expires_ts: int}|null
     */
    public static function verifyAndRotate(PDO $pdo, ?string $cookieValue, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): ?array
    {
        $parsed = self::parseCookie($cookieValue);
        if ($parsed === null) {
            return null;
        }

        $stmt = $pdo->prepare("
            SELECT rt.id AS token_id, rt.user_id, rt.selector, rt.hashed_validator, rt.expires_at,
                   u.full_name, u.email, u.role, u.status, u.auth_version
            FROM remember_tokens rt
            JOIN users u ON rt.user_id = u.id
            WHERE rt.selector = ? AND rt.expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$parsed['selector']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $incomingHash = hash('sha256', $parsed['validator']);
        if (!hash_equals((string) $row['hashed_validator'], $incomingHash)) {
            // Possible stolen/replayed remember-me cookie: revoke ALL persistent tokens for this user
            self::revokeAllForUser($pdo, (int) $row['user_id']);
            return null;
        }

        $status = (string) ($row['status'] ?? '');
        $role = (string) ($row['role'] ?? '');
        if ($status !== 'active' || !in_array($role, self::RECOGNIZED_ROLES, true)) {
            self::revokeBySelector($pdo, $parsed['selector']);
            return null;
        }

        // Rotate validator & extend rolling expiry
        $ttl = max(300, $ttlSeconds);
        $newValidator = bin2hex(random_bytes(32));
        $newHashed = hash('sha256', $newValidator);
        $newExpiresTs = time() + $ttl;
        $newExpiresAt = date('Y-m-d H:i:s', $newExpiresTs);

        $upd = $pdo->prepare("UPDATE remember_tokens SET hashed_validator = ?, expires_at = ? WHERE id = ?");
        $upd->execute([$newHashed, $newExpiresAt, (int) $row['token_id']]);

        return [
            'user' => [
                'id'           => (int) $row['user_id'],
                'full_name'    => (string) $row['full_name'],
                'email'        => (string) $row['email'],
                'role'         => $role,
                'status'       => $status,
                'auth_version' => (int) ($row['auth_version'] ?? 1),
            ],
            'new_cookie_value' => $parsed['selector'] . ':' . $newValidator,
            'expires_ts'       => $newExpiresTs,
        ];
    }

    /**
     * Revoke a single remember-me token by selector.
     */
    public static function revokeBySelector(PDO $pdo, string $selector): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $selector)) {
            return;
        }
        $stmt = $pdo->prepare("DELETE FROM remember_tokens WHERE selector = ?");
        $stmt->execute([$selector]);
    }

    /**
     * Revoke the remember-me token referenced by a cookie value.
     */
    public static function revokeByCookie(PDO $pdo, ?string $cookieValue): void
    {
        $parsed = self::parseCookie($cookieValue);
        if ($parsed !== null) {
            self::revokeBySelector($pdo, $parsed['selector']);
        }
    }

    /**
     * Revoke all active remember-me tokens for a user (e.g., sign out all devices / password change).
     */
    public static function revokeAllForUser(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }

    /**
     * Count active (unexpired) remembered sessions/devices for a user.
     */
    public static function countActiveTokensForUser(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM remember_tokens WHERE user_id = ? AND expires_at > NOW()");
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Set the HTTP-only persistent remember-me authentication cookie.
     */
    public static function setAuthCookie(string $cookieValue, int $expiresTs): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE_NAME, $cookieValue, self::cookieOptions($expiresTs, true));
    }

    /**
     * Clear the persistent remember-me authentication cookie.
     */
    public static function clearAuthCookie(): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE_NAME, '', self::cookieOptions(time() - 3600, true));
        }
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    /**
     * Store a non-sensitive remembered email cookie so the login form pre-fills email & checkbox.
     */
    public static function rememberLoginEmail(string $email, int $expiresTs): void
    {
        $normalized = EmailNormalizer::normalize($email);
        if (!EmailNormalizer::isValid($normalized) || headers_sent()) {
            return;
        }
        setcookie(self::EMAIL_COOKIE_NAME, $normalized, self::cookieOptions($expiresTs, true));
    }

    /**
     * Retrieve the validated remembered email from cookie (or empty string).
     */
    public static function getRememberedEmail(): string
    {
        $raw = (string) ($_COOKIE[self::EMAIL_COOKIE_NAME] ?? '');
        if ($raw === '') {
            return '';
        }
        $normalized = EmailNormalizer::normalize($raw);
        return EmailNormalizer::isValid($normalized) ? $normalized : '';
    }

    /**
     * Clear the remembered login email cookie.
     */
    public static function clearRememberedEmail(): void
    {
        if (!headers_sent()) {
            setcookie(self::EMAIL_COOKIE_NAME, '', self::cookieOptions(time() - 3600, true));
        }
        unset($_COOKIE[self::EMAIL_COOKIE_NAME]);
    }

    /**
     * Build consistent cookie flags across set and delete operations.
     *
     * @return array<string, mixed>
     */
    private static function cookieOptions(int $expiresTs, bool $httpOnly): array
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);

        $options = [
            'expires'  => $expiresTs,
            'path'     => '/',
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ];
        if ($isHttps) {
            $options['secure'] = true;
        }
        return $options;
    }
}
