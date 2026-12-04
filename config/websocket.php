<?php
// config/websocket.php
require_once __DIR__ . '/constants.php';

// WebSocket Server Configuration
if (!defined('WS_HOST')) {
    define('WS_HOST', '0.0.0.0');
}

if (!defined('WS_PORT')) {
    define('WS_PORT', (int) (class_exists(\VMS\Core\Env::class) ? \VMS\Core\Env::get('WEBSOCKET_PORT', 8080) : (getenv('WEBSOCKET_PORT') ?: 8080)));
}

// Client connection settings (127.0.0.1 avoids Windows IPv6 ::1 vs IPv4 0.0.0.0 mismatch)
if (!defined('WS_CLIENT_HOST')) {
    $clientHost = class_exists(\VMS\Core\Env::class) ? (string) \VMS\Core\Env::get('WEBSOCKET_HOST', '127.0.0.1') : (string) (getenv('WEBSOCKET_HOST') ?: '127.0.0.1');
    define('WS_CLIENT_HOST', $clientHost !== '' ? $clientHost : '127.0.0.1');
}

if (!defined('WS_CLIENT_PORT')) {
    define('WS_CLIENT_PORT', WS_PORT);
}

// Secret key for internal IPC & signed browser tokens.
// IMPORTANT: Normalize path casing & slashes so Apache (C:\...) and CLI (c:\...) always derive the exact same key on Windows.
if (!defined('WS_SECRET_KEY')) {
    $envSecret = class_exists(\VMS\Core\Env::class) ? (string) \VMS\Core\Env::get('WS_SECRET_KEY', '') : (string) (getenv('WS_SECRET_KEY') ?: '');
    if ($envSecret !== '') {
        define('WS_SECRET_KEY', $envSecret);
    } else {
        $canonicalDir = strtolower(str_replace('\\', '/', realpath(__DIR__) ?: __DIR__));
        define('WS_SECRET_KEY', 'vms_websocket_secure_token_' . md5($canonicalDir));
    }
}

// Polling interval in microseconds for the WebSocket server's DB event queue (200ms = 200000us)
if (!defined('WS_QUEUE_INTERVAL_US')) {
    define('WS_QUEUE_INTERVAL_US', 200000);
}

// Client fallback polling interval in milliseconds when WebSocket is disconnected
if (!defined('WS_FALLBACK_POLL_MS')) {
    define('WS_FALLBACK_POLL_MS', 15000);
}
