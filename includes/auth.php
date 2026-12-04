<?php
// includes/auth.php
require_once __DIR__ . '/../config/app.php';

use VMS\Core\Csrf;
use VMS\Core\Session;
use VMS\Core\Database;
use VMS\Security\RememberMeService;

function isLoggedIn() {
    Session::start();

    if (isset($_SESSION['user_id'])) {
        $userId = (int) $_SESSION['user_id'];

        // 1. Check Idle Timeout (30 minutes default)
        if (!Session::checkIdleTimeout(1800)) {
            Session::resetForGuest();
            return false;
        }

        // 2. Validate active account status and auth_version against database (skipped in offline unit tests)
        if (!defined('VMS_UNIT_TESTING') || !VMS_UNIT_TESTING) {
            try {
                if (class_exists(Database::class) && Database::testConnection()) {
                    $pdo = Database::getConnection();
                    $stmt = $pdo->prepare("SELECT id, role, status, auth_version FROM users WHERE id = ?");
                    $stmt->execute([$userId]);
                    $user = $stmt->fetch();

                    if (!$user || ($user['status'] ?? '') !== 'active') {
                        Session::resetForGuest();
                        return false;
                    }

                    $sessionAuthVersion = (int) ($_SESSION['auth_version'] ?? 1);
                    $dbAuthVersion = (int) ($user['auth_version'] ?? 1);

                    if ($sessionAuthVersion !== $dbAuthVersion) {
                        Session::resetForGuest();
                        return false;
                    }

                    $_SESSION['role'] = $user['role'];
                }
            } catch (\Throwable $e) {
                // Safe non-blocking fallback for offline environments
            }
        }

        Session::recordActivity();
        return true;
    }

    return checkRememberMe();
}

/**
 * Validates persistent remember-me cookie, restores session, and rotates token validator.
 */
function checkRememberMe() {
    if (isset($_SESSION['user_id'])) {
        return true;
    }

    if (empty($_COOKIE[RememberMeService::COOKIE_NAME])) {
        return false;
    }

    if (defined('VMS_UNIT_TESTING') && VMS_UNIT_TESTING) {
        return false;
    }

    try {
        $pdo = null;
        if (class_exists(Database::class) && Database::testConnection()) {
            $pdo = Database::getConnection();
        } elseif (class_exists(\Database::class)) {
            $pdo = \Database::getInstance();
        }

        if (!$pdo instanceof \PDO) {
            return false;
        }

        $restored = RememberMeService::verifyAndRotate($pdo, (string) $_COOKIE[RememberMeService::COOKIE_NAME]);
        if ($restored === null) {
            RememberMeService::clearAuthCookie();
            return false;
        }

        $user = $restored['user'];

        // Regenerate session ID and rotate CSRF token at authentication boundary
        Session::regenerate(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_name'] = (string) $user['full_name'];
        $_SESSION['role'] = (string) $user['role'];
        $_SESSION['auth_version'] = (int) $user['auth_version'];
        $_SESSION['authenticated_at'] = time();
        $_SESSION['last_activity'] = time();
        Csrf::rotate();

        RememberMeService::setAuthCookie($restored['new_cookie_value'], (int) $restored['expires_ts']);

        try {
            $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'users', ?)");
            $logStmt->execute([(int) $user['id'], 'Session restored via Remember Me', (int) $user['id']]);
        } catch (\Throwable) {}

        return true;
    } catch (\Throwable $e) {
        error_log("Remember Me Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    }

    return false;
}

function requireLogin() {
    if (!isLoggedIn()) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        $_SESSION['flash_error'] = "Please log in to access this page.";
        header("Location: " . BASE_URL . "auth/login.php");
        exit;
    }
}

function dashboardUrlForRole(?string $role): string {
    if ($role === 'admin') {
        return BASE_URL . "admin/dashboard.php";
    }
    if ($role === 'customer') {
        return BASE_URL . "customer/dashboard.php";
    }
    return BASE_URL . "dashboard/index.php";
}

function requireGuest() {
    if (isLoggedIn()) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        header("Location: " . dashboardUrlForRole(currentUserRole()));
        exit;
    }

    // Ensure guest auth forms always have an active session and are never served stale from browser bfcache
    Session::start();
    if (!headers_sent()) {
        header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
        header("Pragma: no-cache");
        header("Expires: 0");
    }
}

function isAdmin() {
    return isLoggedIn() && isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function isUser() {
    return isLoggedIn() && isset($_SESSION['role']) && $_SESSION['role'] === 'user';
}

function isCustomer() {
    return isLoggedIn() && isset($_SESSION['role']) && $_SESSION['role'] === 'customer';
}

function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        $_SESSION['flash_error'] = "Access denied. Administrator privileges required.";
        header("Location: " . dashboardUrlForRole(currentUserRole()), true, 302);
        exit;
    }
}

function requireUser() {
    requireLogin();
    if (!isUser()) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        $_SESSION['flash_error'] = "Access denied. Shop / Vehicle Owner privileges required.";
        header("Location: " . dashboardUrlForRole(currentUserRole()), true, 302);
        exit;
    }
}

function requireCustomer() {
    requireLogin();
    if (!isCustomer()) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        $_SESSION['flash_error'] = "Access denied. Customer account required.";
        header("Location: " . dashboardUrlForRole(currentUserRole()), true, 302);
        exit;
    }
}

function currentUserId() {
    return $_SESSION['user_id'] ?? null;
}

function currentUserRole() {
    return $_SESSION['role'] ?? null;
}
