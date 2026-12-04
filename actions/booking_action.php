<?php
// actions/booking_action.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../helpers/websocket_helper.php';
require_once __DIR__ . '/../helpers/mail_helper.php';

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . dashboardUrlForRole(currentUserRole()));
    exit;
}

if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
    $_SESSION['flash_error'] = "Invalid request or security token expired. Please try again.";
    header("Location: " . dashboardUrlForRole(currentUserRole()));
    exit;
}

$action = (string) ($_POST['action'] ?? '');
$userId = (int) $_SESSION['user_id'];
$role = (string) ($_SESSION['role'] ?? '');

try {
    $pdo = Database::getInstance();

    if ($action === 'create_booking') {
        if ($role !== 'customer') {
            $_SESSION['flash_error'] = "Only customer accounts can submit advance service bookings.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $shopOwnerId = (int) ($_POST['shop_owner_id'] ?? 0);
        $mtId = !empty($_POST['maintenance_type_id']) && is_numeric($_POST['maintenance_type_id']) ? (int) $_POST['maintenance_type_id'] : null;
        $serviceType = trim((string) ($_POST['service_type'] ?? ''));

        // If maintenance_type_id chosen and service_type empty, resolve name from catalog
        if ($mtId !== null) {
            $mtStmt = $pdo->prepare("SELECT id, name FROM maintenance_types WHERE id = ? AND is_active = 1");
            $mtStmt->execute([$mtId]);
            $mtRow = $mtStmt->fetch();
            if ($mtRow) {
                if ($serviceType === '') {
                    $serviceType = (string) $mtRow['name'];
                }
            } else {
                $mtId = null;
            }
        }

        $payload = [
            'shop_owner_id'  => $shopOwnerId,
            'service_type'   => $serviceType,
            'vehicle_make'   => trim((string) ($_POST['vehicle_make'] ?? '')),
            'vehicle_model'  => trim((string) ($_POST['vehicle_model'] ?? '')),
            'vehicle_year'   => !empty($_POST['vehicle_year']) ? (int) $_POST['vehicle_year'] : null,
            'plate_number'   => strtoupper(trim((string) ($_POST['plate_number'] ?? ''))),
            'preferred_date' => trim((string) ($_POST['preferred_date'] ?? '')),
            'preferred_time' => trim((string) ($_POST['preferred_time'] ?? '09:00')),
            'customer_notes' => trim((string) ($_POST['customer_notes'] ?? '')),
        ];

        $errors = BookingWorkflow::validateBookingPayload($payload);
        if (!empty($errors)) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header("Location: " . BASE_URL . "customer/book.php");
            exit;
        }

        // Verify selected shop owner is an active 'user' account
        $ownerStmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = ? AND role = 'user' AND status = 'active'");
        $ownerStmt->execute([$shopOwnerId]);
        $shopOwner = $ownerStmt->fetch();
        if (!$shopOwner) {
            $_SESSION['flash_error'] = "Selected shop is unavailable. Please choose another shop.";
            header("Location: " . BASE_URL . "customer/book.php");
            exit;
        }

        $bookingCode = BookingWorkflow::generateBookingCode(str_replace('-', '', $payload['preferred_date']));
        $initialProgress = BookingWorkflow::progressForStatus('Pending');

        $pdo->beginTransaction();

        $ins = $pdo->prepare("
            INSERT INTO service_bookings (
                booking_code, customer_id, shop_owner_id, maintenance_type_id, service_type,
                vehicle_make, vehicle_model, vehicle_year, plate_number,
                preferred_date, preferred_time, customer_notes, status, progress_percent
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)
        ");
        $ins->execute([
            $bookingCode,
            $userId,
            $shopOwnerId,
            $mtId,
            $payload['service_type'],
            $payload['vehicle_make'],
            $payload['vehicle_model'],
            $payload['vehicle_year'],
            $payload['plate_number'],
            $payload['preferred_date'],
            $payload['preferred_time'],
            $payload['customer_notes'] !== '' ? $payload['customer_notes'] : null,
            $initialProgress,
        ]);
        $bookingId = (int) $pdo->lastInsertId();

        // Initial timeline update
        $updTimeline = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, 'Pending', ?, ?)
        ");
        $updTimeline->execute([
            $bookingId,
            $userId,
            $initialProgress,
            "Advance service booking submitted for {$payload['preferred_date']} at " . (BookingWorkflow::TIME_SLOTS[$payload['preferred_time']] ?? $payload['preferred_time']) . ".",
        ]);

        // Notify shop owner
        $customerName = (string) ($_SESSION['user_name'] ?? 'Customer');
        $notifTitle = "New Service Booking ({$bookingCode})";
        $notifMsg = "{$customerName} booked {$payload['service_type']} for {$payload['vehicle_make']} {$payload['vehicle_model']} ({$payload['plate_number']}) on {$payload['preferred_date']}.";
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, is_read)
            VALUES (?, 'BOOKING', ?, ?, 0)
        ");
        $notifStmt->execute([$shopOwnerId, $notifTitle, $notifMsg]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Created service booking {$bookingCode}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent($shopOwnerId, $notifTitle, $notifMsg, [
            'booking_id'       => $bookingId,
            'booking_code'     => $bookingCode,
            'status'           => 'Pending',
            'progress_percent' => $initialProgress,
            'note'             => "Advance service booking submitted by {$customerName}.",
            'updated_by_name'  => $customerName,
            'target_url'       => BASE_URL . 'bookings/manage.php?id=' . $bookingId,
        ], 'BOOKING');

        // Send booking confirmation email to customer and alert email to shop owner via Mailpit/SMTP
        try {
            $custEmailStmt = $pdo->prepare("SELECT email, full_name FROM users WHERE id = ? LIMIT 1");
            $custEmailStmt->execute([$userId]);
            $custRow = $custEmailStmt->fetch();
            $bookingMailData = [
                'booking_code'   => $bookingCode,
                'service_type'   => $payload['service_type'],
                'vehicle_make'   => $payload['vehicle_make'],
                'vehicle_model'  => $payload['vehicle_model'],
                'plate_number'   => $payload['plate_number'],
                'schedule_label' => date('M d, Y', strtotime($payload['preferred_date'])) . ' at ' . (BookingWorkflow::TIME_SLOTS[$payload['preferred_time']] ?? $payload['preferred_time']),
            ];
            if ($custRow && !empty($custRow['email']) && MailHelper::isEmailEnabledForUser($pdo, $userId)) {
                MailHelper::sendBookingConfirmation($custRow['email'], $custRow['full_name'], $bookingMailData, BASE_URL . 'customer/track.php?id=' . $bookingId, false);
            }
            if (!empty($shopOwner['email']) && MailHelper::isEmailEnabledForUser($pdo, $shopOwnerId)) {
                MailHelper::sendBookingConfirmation($shopOwner['email'], $shopOwner['full_name'], $bookingMailData, BASE_URL . 'bookings/manage.php?id=' . $bookingId, true);
            }
        } catch (\Throwable) {}

        $_SESSION['flash_success'] = "Booking {$bookingCode} submitted! You can track live progress below.";
        header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
        exit;

    } elseif ($action === 'update_progress') {
        if ($role !== 'user') {
            $_SESSION['flash_error'] = "Only shop owners can update booking service progress.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $newStatus = trim((string) ($_POST['status'] ?? ''));
        $note = trim((string) ($_POST['update_note'] ?? ''));
        $estimatedCost = ($_POST['estimated_cost'] ?? '') !== '' ? max(0.0, round((float) $_POST['estimated_cost'], 2)) : null;
        $finalCost = ($_POST['final_cost'] ?? '') !== '' ? max(0.0, round((float) $_POST['final_cost'], 2)) : null;
        $estCompletionRaw = trim((string) ($_POST['estimated_completion'] ?? ''));
        $estCompletion = null;
        if ($estCompletionRaw !== '') {
            $normalizedDt = str_replace('T', ' ', $estCompletionRaw);
            if (strlen($normalizedDt) === 16) {
                $normalizedDt .= ':00';
            }
            if (strtotime($normalizedDt) !== false) {
                $estCompletion = date('Y-m-d H:i:s', strtotime($normalizedDt));
            }
        }

        if (!in_array($newStatus, BookingWorkflow::STATUSES, true)) {
            $_SESSION['flash_error'] = "Invalid service status selected.";
            header("Location: " . BASE_URL . "bookings/manage.php?id=" . $bookingId);
            exit;
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id, booking_code, customer_id, shop_owner_id, service_type, status
            FROM service_bookings
            WHERE id = ? AND shop_owner_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId, $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . BASE_URL . "bookings/index.php");
            exit;
        }

        $allowedStatuses = BookingWorkflow::allowedOwnerStatuses((string) $booking['status']);
        if (!in_array($newStatus, $allowedStatuses, true)) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking {$booking['booking_code']} is already {$booking['status']} and cannot be changed to {$newStatus}.";
            header("Location: " . BASE_URL . "bookings/manage.php?id=" . $bookingId);
            exit;
        }

        $progress = BookingWorkflow::progressForStatus($newStatus);

        $upd = $pdo->prepare("
            UPDATE service_bookings
            SET status = ?, progress_percent = ?, estimated_cost = ?, final_cost = ?,
                owner_notes = ?, estimated_completion = ?
            WHERE id = ? AND shop_owner_id = ?
        ");
        $upd->execute([
            $newStatus,
            $progress,
            $estimatedCost,
            $finalCost,
            $note !== '' ? $note : null,
            $estCompletion,
            $bookingId,
            $userId,
        ]);

        $timelineNote = $note !== '' ? $note : "Status updated to {$newStatus} ({$progress}%).";
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $newStatus, $progress, $timelineNote]);

        // Notify customer of live progress update
        $notifTitle = "Service Update: {$newStatus} ({$booking['booking_code']})";
        $notifMsg = "{$booking['service_type']} is now '{$newStatus}' ({$progress}%)." . ($note !== '' ? " Note: {$note}" : "");
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, is_read)
            VALUES (?, 'BOOKING_UPDATE', ?, ?, 0)
        ");
        $notifStmt->execute([(int) $booking['customer_id'], $notifTitle, $notifMsg]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Updated booking {$booking['booking_code']} to {$newStatus}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['customer_id'], $notifTitle, $notifMsg, [
            'booking_id'           => $bookingId,
            'booking_code'         => $booking['booking_code'],
            'status'               => $newStatus,
            'progress_percent'     => $progress,
            'estimated_cost'       => $estimatedCost,
            'final_cost'           => $finalCost,
            'estimated_completion' => $estCompletion,
            'note'                 => $timelineNote,
            'updated_by_name'      => (string) ($_SESSION['user_name'] ?? 'Shop Owner'),
            'target_url'           => BASE_URL . 'customer/track.php?id=' . $bookingId,
        ], 'BOOKING_UPDATE');

        // Send milestone email to customer on key stages
        if (in_array($newStatus, ['Confirmed', 'Ready for Pickup', 'Completed', 'Cancelled'], true)) {
            try {
                $cStmt = $pdo->prepare("SELECT email, full_name FROM users WHERE id = ? LIMIT 1");
                $cStmt->execute([(int) $booking['customer_id']]);
                $cRow = $cStmt->fetch();
                if ($cRow && !empty($cRow['email']) && MailHelper::isEmailEnabledForUser($pdo, (int) $booking['customer_id'])) {
                    MailHelper::sendBookingStatusUpdate($cRow['email'], $cRow['full_name'], [
                        'booking_code'     => $booking['booking_code'],
                        'service_type'     => $booking['service_type'],
                        'status'           => $newStatus,
                        'progress_percent' => $progress,
                    ], $timelineNote, BASE_URL . 'customer/track.php?id=' . $bookingId);
                }
            } catch (\Throwable) {}
        }

        $_SESSION['flash_success'] = "Booking {$booking['booking_code']} updated to {$newStatus} ({$progress}%). Customer notified!";
        header("Location: " . BASE_URL . "bookings/manage.php?id=" . $bookingId);
        exit;

    } elseif ($action === 'cancel_booking') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $cancelReason = trim((string) ($_POST['cancel_reason'] ?? ''));

        $pdo->beginTransaction();

        if ($role === 'customer') {
            $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? AND customer_id = ? FOR UPDATE");
            $stmt->execute([$bookingId, $userId]);
        } elseif ($role === 'user') {
            $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? AND shop_owner_id = ? FOR UPDATE");
            $stmt->execute([$bookingId, $userId]);
        } else {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Permission denied.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $booking = $stmt->fetch();
        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . ($role === 'customer' ? BASE_URL . "customer/bookings.php" : BASE_URL . "bookings/index.php"));
            exit;
        }

        if ($role === 'customer' && !BookingWorkflow::canCustomerCancel((string) $booking['status'])) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "This booking can no longer be cancelled because service is already in progress.";
            header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
            exit;
        }

        if ($booking['status'] === 'Completed' || $booking['status'] === 'Cancelled') {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "This booking is already {$booking['status']}.";
            header("Location: " . ($role === 'customer' ? BASE_URL . "customer/track.php?id=" . $bookingId : BASE_URL . "bookings/manage.php?id=" . $bookingId));
            exit;
        }

        $upd = $pdo->prepare("UPDATE service_bookings SET status = 'Cancelled', progress_percent = 0 WHERE id = ?");
        $upd->execute([$bookingId]);

        $actorLabel = $role === 'customer' ? 'Customer' : 'Shop Owner';
        $note = "{$actorLabel} cancelled booking." . ($cancelReason !== '' ? " Reason: {$cancelReason}" : "");
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, 'Cancelled', 0, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $note]);

        // Notify the other party
        $recipientId = ($role === 'customer') ? (int) $booking['shop_owner_id'] : (int) $booking['customer_id'];
        $notifTitle = "Booking Cancelled ({$booking['booking_code']})";
        $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, is_read) VALUES (?, 'BOOKING_CANCELLED', ?, ?, 0)");
        $notifStmt->execute([$recipientId, $notifTitle, $note]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Cancelled booking {$booking['booking_code']}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent($recipientId, $notifTitle, $note, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => 'Cancelled',
            'progress_percent' => 0,
            'note'             => $note,
            'updated_by_name'  => (string) ($_SESSION['user_name'] ?? $actorLabel),
            'requires_refresh' => true,
            'target_url'       => ($role === 'customer' ? BASE_URL . 'bookings/manage.php?id=' : BASE_URL . 'customer/track.php?id=') . $bookingId,
        ], 'BOOKING_CANCELLED');

        $_SESSION['flash_success'] = "Booking {$booking['booking_code']} has been cancelled.";
        header("Location: " . ($role === 'customer' ? BASE_URL . "customer/track.php?id=" . $bookingId : BASE_URL . "bookings/manage.php?id=" . $bookingId));
        exit;

    } elseif ($action === 'create_transaction') {
        if ($role !== 'user') {
            $_SESSION['flash_error'] = "Only shop owners can generate customer transactions.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT sb.*, c.full_name AS customer_name, c.email AS customer_email, c.phone AS customer_phone
            FROM service_bookings sb
            JOIN users c ON sb.customer_id = c.id
            WHERE sb.id = ? AND sb.shop_owner_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId, $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . BASE_URL . "bookings/index.php");
            exit;
        }

        if (!empty($booking['transaction_id'])) {
            $pdo->rollBack();
            header("Location: " . BASE_URL . "transactions/view.php?id=" . (int) $booking['transaction_id']);
            exit;
        }

        $billAmount = (float) ($booking['final_cost'] ?? $booking['estimated_cost'] ?? 0);
        if ($billAmount <= 0.0) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Set an estimated or final cost greater than ₱0.00 before generating a customer invoice.";
            header("Location: " . BASE_URL . "bookings/manage.php?id=" . $bookingId);
            exit;
        }

        $refNo = TransactionCalculator::generateReferenceNo(date('Ymd'));
        $contact = !empty($booking['customer_phone']) ? $booking['customer_phone'] : $booking['customer_email'];
        $desc = sprintf(
            "%s — %s %s (%s) [Booking %s]",
            $booking['service_type'],
            $booking['vehicle_make'],
            $booking['vehicle_model'],
            $booking['plate_number'],
            $booking['booking_code']
        );

        $txIns = $pdo->prepare("
            INSERT INTO customer_transactions (
                user_id, reference_no, customer_name, customer_contact,
                transaction_type, description, amount, amount_paid,
                payment_method, payment_status, transaction_date, notes
            ) VALUES (?, ?, ?, ?, 'Service Billing', ?, ?, 0.00, 'Cash', 'Pending', CURRENT_DATE, ?)
        ");
        $txIns->execute([
            $userId,
            $refNo,
            $booking['customer_name'],
            $contact,
            $desc,
            $billAmount,
            "Generated from service booking {$booking['booking_code']}",
        ]);
        $txId = (int) $pdo->lastInsertId();

        $linkStmt = $pdo->prepare("UPDATE service_bookings SET transaction_id = ? WHERE id = ?");
        $linkStmt->execute([$txId, $bookingId]);

        $invoiceNote = "Invoice {$refNo} generated for ₱" . number_format($billAmount, 2) . " (Pending payment).";
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $booking['status'], (int) $booking['progress_percent'], $invoiceNote]);

        $notifTitle = "Invoice Issued ({$refNo})";
        $notifMsg = "Your shop issued invoice {$refNo} for ₱" . number_format($billAmount, 2) . " on booking {$booking['booking_code']}.";
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, is_read)
            VALUES (?, 'INVOICE', ?, ?, 0)
        ");
        $notifStmt->execute([(int) $booking['customer_id'], $notifTitle, $notifMsg]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'customer_transactions', ?)");
        $logStmt->execute([$userId, "Generated invoice {$refNo} from booking {$booking['booking_code']}", $txId]);

        $pdo->commit();

        WebSocketHelper::transactionEvent($userId, (int) $booking['customer_id'], $notifTitle, $notifMsg, [
            'transaction_id'   => $txId,
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'reference_no'     => $refNo,
            'amount'           => $billAmount,
            'status'           => $booking['status'],
            'progress_percent' => (int) $booking['progress_percent'],
            'note'             => $invoiceNote,
            'updated_by_name'  => (string) ($_SESSION['user_name'] ?? 'Shop Owner'),
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'customer/track.php?id=' . $bookingId,
        ], 'INVOICE');

        if (!empty($booking['customer_email']) && MailHelper::isEmailEnabledForUser($pdo, (int) $booking['customer_id'])) {
            try {
                MailHelper::sendInvoiceOrPaymentReceipt($booking['customer_email'], $booking['customer_name'], [
                    'reference_no'   => $refNo,
                    'amount'         => $billAmount,
                    'amount_paid'    => 0.0,
                    'balance'        => $billAmount,
                    'payment_status' => 'Pending',
                    'is_payment'     => false,
                ], BASE_URL . 'customer/track.php?id=' . $bookingId);
            } catch (\Throwable) {}
        }

        $_SESSION['flash_success'] = "Customer invoice {$refNo} (₱" . number_format($billAmount, 2) . ") generated and customer notified!";
        header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
        exit;

    } elseif ($action === 'quick_advance') {
        if ($role !== 'user') {
            $_SESSION['flash_error'] = "Only shop owners can advance booking progress.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $returnTo = (string) ($_POST['return_to'] ?? 'manage');

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id, booking_code, customer_id, shop_owner_id, service_type, status
            FROM service_bookings
            WHERE id = ? AND shop_owner_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId, $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . BASE_URL . "bookings/index.php");
            exit;
        }

        $nextStage = BookingWorkflow::nextStage((string) $booking['status']);
        if ($nextStage === null) {
            $pdo->rollBack();
            $_SESSION['flash_info'] = "Booking {$booking['booking_code']} is already {$booking['status']}.";
            header("Location: " . ($returnTo === 'index' ? BASE_URL . "bookings/index.php" : BASE_URL . "bookings/manage.php?id=" . $bookingId));
            exit;
        }

        $progress = BookingWorkflow::progressForStatus($nextStage);
        $note = "Advanced service stage from {$booking['status']} to {$nextStage} ({$progress}%).";

        $upd = $pdo->prepare("UPDATE service_bookings SET status = ?, progress_percent = ?, owner_notes = ? WHERE id = ? AND shop_owner_id = ?");
        $upd->execute([$nextStage, $progress, $note, $bookingId, $userId]);

        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $nextStage, $progress, $note]);

        $notifTitle = "Service Update: {$nextStage} ({$booking['booking_code']})";
        $notifMsg = "{$booking['service_type']} moved to '{$nextStage}' ({$progress}%).";
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, is_read)
            VALUES (?, 'BOOKING_UPDATE', ?, ?, 0)
        ");
        $notifStmt->execute([(int) $booking['customer_id'], $notifTitle, $notifMsg]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Quick-advanced booking {$booking['booking_code']} to {$nextStage}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['customer_id'], $notifTitle, $notifMsg, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => $nextStage,
            'progress_percent' => $progress,
            'note'             => $note,
            'updated_by_name'  => (string) ($_SESSION['user_name'] ?? 'Shop Owner'),
            'target_url'       => BASE_URL . 'customer/track.php?id=' . $bookingId,
        ], 'BOOKING_UPDATE');

        if (in_array($nextStage, ['Confirmed', 'Ready for Pickup', 'Completed'], true)) {
            try {
                $cStmt = $pdo->prepare("SELECT email, full_name FROM users WHERE id = ? LIMIT 1");
                $cStmt->execute([(int) $booking['customer_id']]);
                $cRow = $cStmt->fetch();
                if ($cRow && !empty($cRow['email']) && MailHelper::isEmailEnabledForUser($pdo, (int) $booking['customer_id'])) {
                    MailHelper::sendBookingStatusUpdate($cRow['email'], $cRow['full_name'], [
                        'booking_code'     => $booking['booking_code'],
                        'service_type'     => $booking['service_type'],
                        'status'           => $nextStage,
                        'progress_percent' => $progress,
                    ], $note, BASE_URL . 'customer/track.php?id=' . $bookingId);
                }
            } catch (\Throwable) {}
        }

        $_SESSION['flash_success'] = "Booking {$booking['booking_code']} advanced to {$nextStage} ({$progress}%). Customer notified!";
        header("Location: " . ($returnTo === 'index' ? BASE_URL . "bookings/index.php" : BASE_URL . "bookings/manage.php?id=" . $bookingId));
        exit;

    } elseif ($action === 'reschedule_booking') {
        if ($role !== 'customer') {
            $_SESSION['flash_error'] = "Only customers can reschedule their own bookings.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $newDate = trim((string) ($_POST['preferred_date'] ?? ''));
        $newTime = trim((string) ($_POST['preferred_time'] ?? ''));
        $reason = trim((string) ($_POST['reschedule_reason'] ?? ''));

        $errors = BookingWorkflow::validateReschedulePayload($newDate, $newTime);
        if (!empty($errors)) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
            exit;
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? AND customer_id = ? FOR UPDATE");
        $stmt->execute([$bookingId, $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . BASE_URL . "customer/bookings.php");
            exit;
        }

        if (!BookingWorkflow::canCustomerReschedule((string) $booking['status'])) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Bookings can only be rescheduled before vehicle check-in.";
            header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
            exit;
        }

        $upd = $pdo->prepare("UPDATE service_bookings SET preferred_date = ?, preferred_time = ? WHERE id = ? AND customer_id = ?");
        $upd->execute([$newDate, $newTime, $bookingId, $userId]);

        $slotLabel = BookingWorkflow::TIME_SLOTS[$newTime] ?? $newTime;
        $note = "Customer rescheduled appointment to {$newDate} at {$slotLabel}." . ($reason !== '' ? " Reason: {$reason}" : "");
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $booking['status'], (int) $booking['progress_percent'], $note]);

        $notifTitle = "Booking Rescheduled ({$booking['booking_code']})";
        $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, is_read) VALUES (?, 'BOOKING_UPDATE', ?, ?, 0)");
        $notifStmt->execute([(int) $booking['shop_owner_id'], $notifTitle, $note]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Rescheduled booking {$booking['booking_code']} to {$newDate} {$newTime}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['shop_owner_id'], $notifTitle, $note, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => $booking['status'],
            'progress_percent' => (int) $booking['progress_percent'],
            'note'             => $note,
            'updated_by_name'  => (string) ($_SESSION['user_name'] ?? 'Customer'),
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'bookings/manage.php?id=' . $bookingId,
        ], 'BOOKING_UPDATE');

        $_SESSION['flash_success'] = "Appointment rescheduled to " . date('M d, Y', strtotime($newDate)) . " at {$slotLabel}.";
        header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
        exit;

    } elseif ($action === 'add_customer_note') {
        if ($role !== 'customer') {
            $_SESSION['flash_error'] = "Only customers can post customer booking messages.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $message = trim((string) ($_POST['customer_message'] ?? ''));

        if ($message === '' || mb_strlen($message) > 500) {
            $_SESSION['flash_error'] = "Message must be between 1 and 500 characters.";
            header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
            exit;
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? AND customer_id = ? FOR UPDATE");
        $stmt->execute([$bookingId, $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found or permission denied.";
            header("Location: " . BASE_URL . "customer/bookings.php");
            exit;
        }

        if (!BookingWorkflow::canCustomerMessage((string) $booking['status'])) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Cannot post messages on a {$booking['status']} booking.";
            header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
            exit;
        }

        $timelineNote = "Customer message: {$message}";
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $booking['status'], (int) $booking['progress_percent'], $timelineNote]);

        $customerName = (string) ($_SESSION['user_name'] ?? 'Customer');
        $notifTitle = "Message on {$booking['booking_code']}";
        $notifMsg = "{$customerName}: {$message}";
        $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, is_read) VALUES (?, 'BOOKING_UPDATE', ?, ?, 0)");
        $notifStmt->execute([(int) $booking['shop_owner_id'], $notifTitle, $notifMsg]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['shop_owner_id'], $notifTitle, $notifMsg, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => $booking['status'],
            'progress_percent' => (int) $booking['progress_percent'],
            'note'             => $timelineNote,
            'updated_by_name'  => $customerName,
            'target_url'       => BASE_URL . 'bookings/manage.php?id=' . $bookingId,
        ], 'BOOKING_UPDATE');

        $_SESSION['flash_success'] = "Your message has been sent to the shop.";
        header("Location: " . BASE_URL . "customer/track.php?id=" . $bookingId);
        exit;

    } elseif ($action === 'admin_reassign_shop') {
        if ($role !== 'admin') {
            $_SESSION['flash_error'] = "Administrator privileges required.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $newShopOwnerId = (int) ($_POST['shop_owner_id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? FOR UPDATE");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        if ($booking['status'] === 'Completed' || $booking['status'] === 'Cancelled') {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Cannot reassign a {$booking['status']} booking.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        $ownerStmt = $pdo->prepare("SELECT id, full_name FROM users WHERE id = ? AND role = 'user' AND status = 'active'");
        $ownerStmt->execute([$newShopOwnerId]);
        $newOwner = $ownerStmt->fetch();

        if (!$newOwner) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Selected shop owner is not active or invalid.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        if ((int) $booking['shop_owner_id'] === $newShopOwnerId) {
            $pdo->rollBack();
            $_SESSION['flash_info'] = "Booking {$booking['booking_code']} is already assigned to {$newOwner['full_name']}.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        $upd = $pdo->prepare("UPDATE service_bookings SET shop_owner_id = ? WHERE id = ?");
        $upd->execute([$newShopOwnerId, $bookingId]);

        $note = "Administrator reassigned booking to shop owner {$newOwner['full_name']}." . ($reason !== '' ? " Reason: {$reason}" : "");
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $booking['status'], (int) $booking['progress_percent'], $note]);

        // Notify customer and new shop owner
        $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, is_read) VALUES (?, 'BOOKING_UPDATE', ?, ?, 0)");
        $notifStmt->execute([(int) $booking['customer_id'], "Shop Reassigned ({$booking['booking_code']})", $note]);
        $notifStmt->execute([$newShopOwnerId, "Booking Assigned ({$booking['booking_code']})", "Administrator assigned {$booking['service_type']} ({$booking['plate_number']}) to your shop."]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, actor_type, action, table_name, record_id) VALUES (?, 'ADMIN', ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Reassigned booking {$booking['booking_code']} to owner #{$newShopOwnerId}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['customer_id'], "Shop Reassigned ({$booking['booking_code']})", $note, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => $booking['status'],
            'progress_percent' => (int) $booking['progress_percent'],
            'note'             => $note,
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'customer/track.php?id=' . $bookingId,
        ], 'BOOKING_UPDATE', false);

        WebSocketHelper::bookingEvent($newShopOwnerId, "Booking Assigned ({$booking['booking_code']})", "Administrator assigned {$booking['service_type']} ({$booking['plate_number']}) to your shop.", [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => $booking['status'],
            'progress_percent' => (int) $booking['progress_percent'],
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'bookings/manage.php?id=' . $bookingId,
        ], 'BOOKING', true);

        $_SESSION['flash_success'] = "Booking {$booking['booking_code']} reassigned to {$newOwner['full_name']}.";
        header("Location: " . BASE_URL . "admin/bookings.php");
        exit;

    } elseif ($action === 'admin_force_cancel') {
        if ($role !== 'admin') {
            $_SESSION['flash_error'] = "Administrator privileges required.";
            header("Location: " . dashboardUrlForRole($role));
            exit;
        }

        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $reason = trim((string) ($_POST['cancel_reason'] ?? ''));

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM service_bookings WHERE id = ? FOR UPDATE");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking not found.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        if ($booking['status'] === 'Completed' || $booking['status'] === 'Cancelled') {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Booking is already {$booking['status']}.";
            header("Location: " . BASE_URL . "admin/bookings.php");
            exit;
        }

        $pdo->prepare("UPDATE service_bookings SET status = 'Cancelled', progress_percent = 0 WHERE id = ?")->execute([$bookingId]);

        $note = "Administrator cancelled booking." . ($reason !== '' ? " Reason: {$reason}" : "");
        $tStmt = $pdo->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, 'Cancelled', 0, ?)
        ");
        $tStmt->execute([$bookingId, $userId, $note]);

        $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, is_read) VALUES (?, 'BOOKING_CANCELLED', ?, ?, 0)");
        $notifStmt->execute([(int) $booking['customer_id'], "Booking Cancelled ({$booking['booking_code']})", $note]);
        $notifStmt->execute([(int) $booking['shop_owner_id'], "Booking Cancelled ({$booking['booking_code']})", $note]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, actor_type, action, table_name, record_id) VALUES (?, 'ADMIN', ?, 'service_bookings', ?)");
        $logStmt->execute([$userId, "Admin cancelled booking {$booking['booking_code']}", $bookingId]);

        $pdo->commit();

        WebSocketHelper::bookingEvent((int) $booking['customer_id'], "Booking Cancelled ({$booking['booking_code']})", $note, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => 'Cancelled',
            'progress_percent' => 0,
            'note'             => $note,
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'customer/track.php?id=' . $bookingId,
        ], 'BOOKING_CANCELLED', false);

        WebSocketHelper::bookingEvent((int) $booking['shop_owner_id'], "Booking Cancelled ({$booking['booking_code']})", $note, [
            'booking_id'       => $bookingId,
            'booking_code'     => $booking['booking_code'],
            'status'           => 'Cancelled',
            'progress_percent' => 0,
            'note'             => $note,
            'requires_refresh' => true,
            'target_url'       => BASE_URL . 'bookings/manage.php?id=' . $bookingId,
        ], 'BOOKING_CANCELLED', true);

        $_SESSION['flash_success'] = "Booking {$booking['booking_code']} cancelled by administrator.";
        header("Location: " . BASE_URL . "admin/bookings.php");
        exit;
    }

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Booking Action Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "A database error occurred while processing the booking.";
    header("Location: " . dashboardUrlForRole($role));
    exit;
}

header("Location: " . dashboardUrlForRole($role));
exit;
