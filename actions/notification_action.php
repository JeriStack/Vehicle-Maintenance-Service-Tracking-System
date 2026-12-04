<?php
// actions/notification_action.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../helpers/websocket_helper.php';

requireLogin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$id = $_GET['id'] ?? $_POST['id'] ?? null;
$userId = $_SESSION['user_id'];

$pdo = Database::getInstance();

// 1. Polling fallback / AJAX unread check
if ($action === 'check_unread') {
    header('Content-Type: application/json');
    try {
        $role = (string) ($_SESSION['role'] ?? 'user');

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmt->execute([$userId]);
        $unreadCount = (int)$stmt->fetchColumn();

        $nstmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
        $nstmt->execute([$userId]);
        $latest = $nstmt->fetchAll();

        // Also expose lightweight booking state signature so dashboards & live tracker auto-sync even in HTTP fallback mode
        $pendingBookings = 0;
        $bookingVersion = '';
        if ($role === 'customer') {
            $bStmt = $pdo->prepare("SELECT MAX(updated_at) AS max_upd, COUNT(*) AS cnt FROM service_bookings WHERE customer_id = ?");
            $bStmt->execute([$userId]);
            $bRow = $bStmt->fetch();
            $bookingVersion = ($bRow['max_upd'] ?? '') . ':' . ($bRow['cnt'] ?? 0);
        } elseif ($role === 'user') {
            $bStmt = $pdo->prepare("
                SELECT
                    SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
                    MAX(updated_at) AS max_upd,
                    COUNT(*) AS cnt
                FROM service_bookings
                WHERE shop_owner_id = ?
            ");
            $bStmt->execute([$userId]);
            $bRow = $bStmt->fetch();
            $pendingBookings = (int) ($bRow['pending'] ?? 0);
            $bookingVersion = ($bRow['max_upd'] ?? '') . ':' . ($bRow['cnt'] ?? 0);
        } elseif ($role === 'admin') {
            $bRow = $pdo->query("
                SELECT
                    SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
                    MAX(updated_at) AS max_upd,
                    COUNT(*) AS cnt
                FROM service_bookings
            ")->fetch();
            $pendingBookings = (int) ($bRow['pending'] ?? 0);
            $bookingVersion = ($bRow['max_upd'] ?? '') . ':' . ($bRow['cnt'] ?? 0);
        }

        echo json_encode([
            'status'          => 'ok',
            'unread_count'    => $unreadCount,
            'latest'          => $latest,
            'pending_bookings'=> $pendingBookings,
            'booking_version' => $bookingVersion,
            'time'            => date('Y-m-d H:i:s')
        ]);
    } catch (\Throwable $e) {
        error_log("Notification Poll Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to load notifications.']);
    }
    exit;
}

// 2. AJAX mark as read
if ($action === 'mark_read_ajax') {
    header('Content-Type: application/json');
    try {
        if ($id === 'all' || empty($id)) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0");
            $stmt->execute([$userId]);
            WebSocketHelper::notificationRead($userId, 'all');
        } else {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ?");
            $stmt->execute([(int)$id, $userId]);
            WebSocketHelper::notificationRead($userId, (int)$id);
        }
        echo json_encode(['status' => 'ok']);
    } catch (\Throwable $e) {
        error_log("Notification Read Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to update notification status.']);
    }
    exit;
}

// 3. Standard web redirects
if ($action === 'delete' && $id) {
    header("Location: " . BASE_URL . "notifications/delete.php?id=" . urlencode($id));
    exit;
} elseif ($action === 'mark_read') {
    header("Location: " . BASE_URL . "notifications/mark_read.php?id=" . urlencode($id ?? 'all'));
    exit;
}

header("Location: " . BASE_URL . "notifications/index.php");
exit;
