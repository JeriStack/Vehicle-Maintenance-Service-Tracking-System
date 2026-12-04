<?php
// config/mail.php
/**
 * Mail & SMTP Configuration (Mailpit-ready by default for local development)
 *
 * Reads values from .env (via VMS\Core\Env) or OS environment variables,
 * supporting both MAIL_* (Laravel/standard .env) and legacy SMTP_* variable names.
 *
 * Mailpit defaults:
 *   SMTP:   127.0.0.1:1025 (no auth, no TLS)
 *   Web UI: http://localhost:8025
 */

$readMailEnv = static function (array $keys, mixed $default = ''): mixed {
    foreach ($keys as $key) {
        if (class_exists(\VMS\Core\Env::class)) {
            $val = \VMS\Core\Env::get($key, '__VMS_MISSING__');
            if ($val !== '__VMS_MISSING__') {
                return $val;
            }
        }
        $envVal = getenv($key);
        if ($envVal !== false) {
            return $envVal;
        }
    }
    return $default;
};

if (!defined('MAIL_DRIVER')) {
    // Options: 'smtp' (Mailpit or production SMTP), 'mail' (PHP mail()), 'log' (logs/mail.log)
    $driver = strtolower(trim((string) $readMailEnv(['MAIL_MAILER', 'MAIL_DRIVER'], 'smtp')));
    define('MAIL_DRIVER', $driver !== '' ? $driver : 'smtp');
}

if (!defined('SMTP_HOST')) {
    define('SMTP_HOST', trim((string) $readMailEnv(['MAIL_HOST', 'SMTP_HOST'], '127.0.0.1')));
}

if (!defined('SMTP_PORT')) {
    define('SMTP_PORT', (int) $readMailEnv(['MAIL_PORT', 'SMTP_PORT'], 1025));
}

if (!defined('SMTP_USER')) {
    define('SMTP_USER', trim((string) $readMailEnv(['MAIL_USERNAME', 'SMTP_USER'], '')));
}

if (!defined('SMTP_PASS')) {
    define('SMTP_PASS', (string) $readMailEnv(['MAIL_PASSWORD', 'SMTP_PASS'], ''));
}

if (!defined('SMTP_ENCRYPTION')) {
    // 'none' / '' / null for Mailpit, 'tls' for STARTTLS (587), 'ssl' for SMTPS (465)
    $enc = $readMailEnv(['MAIL_ENCRYPTION', 'SMTP_ENCRYPTION'], '');
    $encStr = is_string($enc) ? strtolower(trim($enc)) : '';
    if ($encStr === 'null' || $encStr === 'false' || $encStr === 'none') {
        $encStr = '';
    }
    define('SMTP_ENCRYPTION', $encStr);
}

if (!defined('MAIL_FROM_ADDRESS')) {
    define('MAIL_FROM_ADDRESS', trim((string) $readMailEnv(['MAIL_FROM_ADDRESS'], 'noreply@vms.local')));
}

if (!defined('MAIL_FROM_NAME')) {
    define('MAIL_FROM_NAME', trim((string) $readMailEnv(['MAIL_FROM_NAME'], 'VMS Tracker')));
}

if (!defined('MAILPIT_UI_URL')) {
    define('MAILPIT_UI_URL', trim((string) $readMailEnv(['MAILPIT_UI_URL'], 'http://localhost:8025')));
}
