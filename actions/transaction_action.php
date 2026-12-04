<?php
// actions/transaction_action.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../helpers/websocket_helper.php';
require_once __DIR__ . '/../helpers/mail_helper.php';

use VMS\Core\Csrf;
use VMS\Services\TransactionCalculator;

requireUser();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}

if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
    $_SESSION['flash_error'] = "Invalid request or security token expired. Please try again.";
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}

$action = (string) ($_POST['action'] ?? '');
$userId = (int) $_SESSION['user_id'];

try {
    $pdo = Database::getInstance();

    // Helper: verify optional vehicle_id belongs to current owner
    $verifyVehicle = static function (PDO $pdo, ?int $vehicleId, int $userId): ?int {
        if ($vehicleId === null || $vehicleId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT id FROM vehicles WHERE id = ? AND user_id = ?");
        $stmt->execute([$vehicleId, $userId]);
        if (!$stmt->fetch()) {
            throw new \RuntimeException("Permission denied: invalid vehicle selection.");
        }
        return $vehicleId;
    };

    // Helper: verify optional service_record_id belongs to current owner
    $verifyService = static function (PDO $pdo, ?int $serviceId, int $userId): ?int {
        if ($serviceId === null || $serviceId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("
            SELECT sr.id
            FROM service_records sr
            JOIN vehicles v ON sr.vehicle_id = v.id
            WHERE sr.id = ? AND v.user_id = ?
        ");
        $stmt->execute([$serviceId, $userId]);
        if (!$stmt->fetch()) {
            throw new \RuntimeException("Permission denied: invalid service record selection.");
        }
        return $serviceId;
    };

    if ($action === 'create') {
        $payload = [
            'customer_name'     => trim((string) ($_POST['customer_name'] ?? '')),
            'customer_contact'  => trim((string) ($_POST['customer_contact'] ?? '')),
            'transaction_type'  => trim((string) ($_POST['transaction_type'] ?? 'Service Billing')),
            'description'       => trim((string) ($_POST['description'] ?? '')),
            'amount'            => round((float) ($_POST['amount'] ?? 0), 2),
            'amount_paid'       => round((float) ($_POST['amount_paid'] ?? 0), 2),
            'payment_method'    => trim((string) ($_POST['payment_method'] ?? 'Cash')),
            'payment_reference' => trim((string) ($_POST['payment_reference'] ?? '')),
            'transaction_date'  => trim((string) ($_POST['transaction_date'] ?? date('Y-m-d'))),
            'notes'             => trim((string) ($_POST['notes'] ?? '')),
        ];

        $errors = TransactionCalculator::validatePayload($payload);
        if (!empty($errors)) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header("Location: " . BASE_URL . "transactions/create.php");
            exit;
        }

        $vehicleId = $verifyVehicle($pdo, !empty($_POST['vehicle_id']) ? (int) $_POST['vehicle_id'] : null, $userId);
        $serviceId = $verifyService($pdo, !empty($_POST['service_record_id']) ? (int) $_POST['service_record_id'] : null, $userId);

        $amountPaid = TransactionCalculator::normalizeAmountPaid($payload['amount'], $payload['amount_paid']);
        $status = TransactionCalculator::resolvePaymentStatus($payload['amount'], $amountPaid, false);
        $referenceNo = TransactionCalculator::generateReferenceNo(str_replace('-', '', $payload['transaction_date']));

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO customer_transactions (
                user_id, vehicle_id, service_record_id, reference_no,
                customer_name, customer_contact, transaction_type, description,
                amount, amount_paid, payment_method, payment_status, transaction_date, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $userId,
            $vehicleId,
            $serviceId,
            $referenceNo,
            $payload['customer_name'],
            $payload['customer_contact'] !== '' ? $payload['customer_contact'] : null,
            $payload['transaction_type'],
            $payload['description'] !== '' ? $payload['description'] : null,
            $payload['amount'],
            $amountPaid,
            $payload['payment_method'],
            $status,
            $payload['transaction_date'],
            $payload['notes'] !== '' ? $payload['notes'] : null,
        ]);

        $txId = (int) $pdo->lastInsertId();

        // Record initial payment entry in payment ledger if any amount was paid upfront
        if ($amountPaid > 0.0) {
            $payStmt = $pdo->prepare("
                INSERT INTO customer_transaction_payments (
                    transaction_id, user_id, amount, payment_method, payment_reference, notes, paid_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");
            $payStmt->execute([
                $txId,
                $userId,
                $amountPaid,
                $payload['payment_method'],
                $payload['payment_reference'] !== '' ? mb_substr($payload['payment_reference'], 0, 100) : null,
                'Initial payment recorded at transaction creation',
            ]);
        }

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, ?, ?)");
        $logStmt->execute([$userId, "Created customer transaction {$referenceNo}", 'customer_transactions', $txId]);

        $pdo->commit();

        WebSocketHelper::transactionEvent(
            $userId,
            null,
            "Transaction Recorded ({$referenceNo})",
            "{$payload['customer_name']} — ₱" . number_format($payload['amount'], 2) . " ({$status})",
            [
                'transaction_id' => $txId,
                'reference_no'   => $referenceNo,
                'customer'       => $payload['customer_name'],
                'amount'         => $payload['amount'],
                'payment_status' => $status,
                'target_url'     => BASE_URL . 'transactions/view.php?id=' . $txId,
            ],
            'INVOICE'
        );

        $_SESSION['flash_success'] = "Customer transaction {$referenceNo} recorded successfully!";
        header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
        exit;

    } elseif ($action === 'update') {
        $txId = (int) ($_POST['transaction_id'] ?? 0);

        $ownStmt = $pdo->prepare("SELECT id, reference_no, amount_paid, payment_status FROM customer_transactions WHERE id = ? AND user_id = ?");
        $ownStmt->execute([$txId, $userId]);
        $existing = $ownStmt->fetch();
        if (!$existing) {
            $_SESSION['flash_error'] = "Permission denied.";
            header("Location: " . BASE_URL . "transactions/index.php");
            exit;
        }

        $payload = [
            'customer_name'    => trim((string) ($_POST['customer_name'] ?? '')),
            'customer_contact' => trim((string) ($_POST['customer_contact'] ?? '')),
            'transaction_type' => trim((string) ($_POST['transaction_type'] ?? 'Service Billing')),
            'description'      => trim((string) ($_POST['description'] ?? '')),
            'amount'           => round((float) ($_POST['amount'] ?? 0), 2),
            'amount_paid'      => round((float) ($_POST['amount_paid'] ?? 0), 2),
            'payment_method'   => trim((string) ($_POST['payment_method'] ?? 'Cash')),
            'transaction_date' => trim((string) ($_POST['transaction_date'] ?? date('Y-m-d'))),
            'notes'            => trim((string) ($_POST['notes'] ?? '')),
        ];

        $errors = TransactionCalculator::validatePayload($payload);
        if (!empty($errors)) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header("Location: " . BASE_URL . "transactions/edit.php?id=" . $txId);
            exit;
        }

        $vehicleId = $verifyVehicle($pdo, !empty($_POST['vehicle_id']) ? (int) $_POST['vehicle_id'] : null, $userId);
        $serviceId = $verifyService($pdo, !empty($_POST['service_record_id']) ? (int) $_POST['service_record_id'] : null, $userId);

        $isCancelled = (($_POST['payment_status'] ?? '') === 'Cancelled');
        $amountPaid = TransactionCalculator::normalizeAmountPaid($payload['amount'], $payload['amount_paid']);
        $status = TransactionCalculator::resolvePaymentStatus($payload['amount'], $amountPaid, $isCancelled);

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE customer_transactions SET
                vehicle_id = ?, service_record_id = ?, customer_name = ?, customer_contact = ?,
                transaction_type = ?, description = ?, amount = ?, amount_paid = ?,
                payment_method = ?, payment_status = ?, transaction_date = ?, notes = ?
            WHERE id = ? AND user_id = ?
        ");
        $stmt->execute([
            $vehicleId,
            $serviceId,
            $payload['customer_name'],
            $payload['customer_contact'] !== '' ? $payload['customer_contact'] : null,
            $payload['transaction_type'],
            $payload['description'] !== '' ? $payload['description'] : null,
            $payload['amount'],
            $amountPaid,
            $payload['payment_method'],
            $status,
            $payload['transaction_date'],
            $payload['notes'] !== '' ? $payload['notes'] : null,
            $txId,
            $userId,
        ]);

        // Log payment delta in ledger if edited amount_paid increased
        $delta = round($amountPaid - (float) $existing['amount_paid'], 2);
        if ($delta > 0.0) {
            $payStmt = $pdo->prepare("
                INSERT INTO customer_transaction_payments (
                    transaction_id, user_id, amount, payment_method, notes, paid_at
                ) VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $payStmt->execute([$txId, $userId, $delta, $payload['payment_method'], 'Payment adjustment via edit']);
        }

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, ?, ?)");
        $logStmt->execute([$userId, "Updated customer transaction {$existing['reference_no']}", 'customer_transactions', $txId]);

        $pdo->commit();

        $_SESSION['flash_success'] = "Transaction {$existing['reference_no']} updated successfully!";
        header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
        exit;

    } elseif ($action === 'record_payment') {
        $txId = (int) ($_POST['transaction_id'] ?? 0);
        $additionalPayment = round((float) ($_POST['payment_amount'] ?? 0), 2);
        $paymentMethod = trim((string) ($_POST['payment_method'] ?? 'Cash'));
        $paymentReference = trim((string) ($_POST['payment_reference'] ?? ''));
        $paymentNotes = trim((string) ($_POST['payment_notes'] ?? ''));

        if (!in_array($paymentMethod, TransactionCalculator::PAYMENT_METHODS, true)) {
            $paymentMethod = 'Cash';
        }

        $pdo->beginTransaction();

        // Lock transaction row with FOR UPDATE to prevent concurrent double-payment races
        $stmt = $pdo->prepare("
            SELECT id, reference_no, amount, amount_paid, payment_status
            FROM customer_transactions
            WHERE id = ? AND user_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$txId, $userId]);
        $tx = $stmt->fetch();

        if (!$tx) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Permission denied.";
            header("Location: " . BASE_URL . "transactions/index.php");
            exit;
        }

        if ($tx['payment_status'] === 'Cancelled') {
            $pdo->rollBack();
            $_SESSION['flash_error'] = "Cannot record payment on a cancelled transaction.";
            header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
            exit;
        }

        $totalAmount = (float) $tx['amount'];
        $currentPaid = (float) $tx['amount_paid'];
        $remaining = TransactionCalculator::calculateBalance($totalAmount, $currentPaid, $tx['payment_status']);

        if ($remaining <= 0.0) {
            $pdo->rollBack();
            $_SESSION['flash_info'] = "This transaction is already fully paid.";
            header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
            exit;
        }

        if (isset($_POST['mark_full_paid']) && $_POST['mark_full_paid'] === '1') {
            $recordedAmount = $remaining;
            $newPaid = $totalAmount;
        } else {
            if ($additionalPayment <= 0.0) {
                $pdo->rollBack();
                $_SESSION['flash_error'] = "Payment amount must be greater than ₱0.00.";
                header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
                exit;
            }
            if ($additionalPayment > $remaining + 0.001) {
                $pdo->rollBack();
                $_SESSION['flash_error'] = "Payment amount cannot exceed the remaining balance of ₱" . number_format($remaining, 2) . ".";
                header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
                exit;
            }
            $recordedAmount = $additionalPayment;
            $newPaid = TransactionCalculator::normalizeAmountPaid($totalAmount, $currentPaid + $additionalPayment);
        }

        $newStatus = TransactionCalculator::resolvePaymentStatus($totalAmount, $newPaid, false);

        $upd = $pdo->prepare("
            UPDATE customer_transactions
            SET amount_paid = ?, payment_status = ?, payment_method = ?
            WHERE id = ? AND user_id = ?
        ");
        $upd->execute([$newPaid, $newStatus, $paymentMethod, $txId, $userId]);

        $payStmt = $pdo->prepare("
            INSERT INTO customer_transaction_payments (
                transaction_id, user_id, amount, payment_method, payment_reference, notes, paid_at
            ) VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $payStmt->execute([
            $txId,
            $userId,
            $recordedAmount,
            $paymentMethod,
            $paymentReference !== '' ? mb_substr($paymentReference, 0, 100) : null,
            $paymentNotes !== '' ? mb_substr($paymentNotes, 0, 255) : (isset($_POST['mark_full_paid']) ? 'Marked as fully paid' : null),
        ]);

        // If this transaction is linked to a customer service booking, notify the customer and append a timeline entry
        $linkedBooking = null;
        $bStmt = $pdo->prepare("SELECT id, booking_code, customer_id, status, progress_percent FROM service_bookings WHERE transaction_id = ? LIMIT 1");
        $bStmt->execute([$txId]);
        $linkedBooking = $bStmt->fetch() ?: null;

        if ($linkedBooking) {
            $payNote = "Payment of ₱" . number_format($recordedAmount, 2) . " via {$paymentMethod} received on invoice {$tx['reference_no']} (Status: {$newStatus}).";
            $tStmt = $pdo->prepare("
                INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
                VALUES (?, ?, ?, ?, ?)
            ");
            $tStmt->execute([
                (int) $linkedBooking['id'],
                $userId,
                $linkedBooking['status'],
                (int) $linkedBooking['progress_percent'],
                $payNote,
            ]);

            $cNotif = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, is_read)
                VALUES (?, 'PAYMENT', ?, ?, 0)
            ");
            $cNotif->execute([
                (int) $linkedBooking['customer_id'],
                "Payment Confirmed ({$tx['reference_no']})",
                $payNote,
            ]);
        }

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, ?, ?)");
        $logStmt->execute([$userId, "Recorded payment of ₱" . number_format($recordedAmount, 2) . " on {$tx['reference_no']} ({$newStatus})", 'customer_transactions', $txId]);

        $pdo->commit();

        $payTitle = "Payment Confirmed ({$tx['reference_no']})";
        $paySummary = "Payment of ₱" . number_format($recordedAmount, 2) . " via {$paymentMethod} recorded (Status: {$newStatus}).";
        WebSocketHelper::transactionEvent(
            $userId,
            $linkedBooking ? (int) $linkedBooking['customer_id'] : null,
            $payTitle,
            $paySummary,
            [
                'transaction_id'   => $txId,
                'booking_id'       => $linkedBooking ? (int) $linkedBooking['id'] : 0,
                'booking_code'     => $linkedBooking ? $linkedBooking['booking_code'] : '',
                'reference_no'     => $tx['reference_no'],
                'paid_amount'      => $recordedAmount,
                'payment_status'   => $newStatus,
                'status'           => $linkedBooking ? $linkedBooking['status'] : '',
                'progress_percent' => $linkedBooking ? (int) $linkedBooking['progress_percent'] : 0,
                'note'             => $paySummary,
                'requires_refresh' => true,
                'target_url'       => $linkedBooking
                    ? BASE_URL . 'customer/track.php?id=' . (int) $linkedBooking['id']
                    : BASE_URL . 'transactions/view.php?id=' . $txId,
            ],
            'PAYMENT'
        );

        if ($linkedBooking) {
            try {
                $cStmt = $pdo->prepare("SELECT email, full_name FROM users WHERE id = ? LIMIT 1");
                $cStmt->execute([(int) $linkedBooking['customer_id']]);
                $cRow = $cStmt->fetch();
                if ($cRow && !empty($cRow['email']) && MailHelper::isEmailEnabledForUser($pdo, (int) $linkedBooking['customer_id'])) {
                    MailHelper::sendInvoiceOrPaymentReceipt($cRow['email'], $cRow['full_name'], [
                        'reference_no'   => $tx['reference_no'],
                        'amount'         => $totalAmount,
                        'paid_now'       => $recordedAmount,
                        'amount_paid'    => $newPaid,
                        'balance'        => TransactionCalculator::calculateBalance($totalAmount, $newPaid, $newStatus),
                        'payment_method' => $paymentMethod,
                        'payment_status' => $newStatus,
                        'is_payment'     => true,
                    ], BASE_URL . 'customer/track.php?id=' . (int) $linkedBooking['id']);
                }
            } catch (\Throwable) {}
        }

        $_SESSION['flash_success'] = "Payment of ₱" . number_format($recordedAmount, 2) . " recorded! Status is now {$newStatus}.";
        header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
        exit;

    } elseif ($action === 'cancel') {
        $txId = (int) ($_POST['transaction_id'] ?? 0);

        $stmt = $pdo->prepare("SELECT id, reference_no FROM customer_transactions WHERE id = ? AND user_id = ?");
        $stmt->execute([$txId, $userId]);
        $tx = $stmt->fetch();
        if (!$tx) {
            $_SESSION['flash_error'] = "Permission denied.";
            header("Location: " . BASE_URL . "transactions/index.php");
            exit;
        }

        $upd = $pdo->prepare("UPDATE customer_transactions SET payment_status = 'Cancelled' WHERE id = ? AND user_id = ?");
        $upd->execute([$txId, $userId]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, ?, ?)");
        $logStmt->execute([$userId, "Cancelled customer transaction {$tx['reference_no']}", 'customer_transactions', $txId]);

        $_SESSION['flash_success'] = "Transaction {$tx['reference_no']} has been cancelled.";
        header("Location: " . BASE_URL . "transactions/view.php?id=" . $txId);
        exit;

    } elseif ($action === 'delete') {
        $txId = (int) ($_POST['transaction_id'] ?? 0);

        $stmt = $pdo->prepare("SELECT id, reference_no FROM customer_transactions WHERE id = ? AND user_id = ?");
        $stmt->execute([$txId, $userId]);
        $tx = $stmt->fetch();
        if (!$tx) {
            $_SESSION['flash_error'] = "Permission denied.";
            header("Location: " . BASE_URL . "transactions/index.php");
            exit;
        }

        $del = $pdo->prepare("DELETE FROM customer_transactions WHERE id = ? AND user_id = ?");
        $del->execute([$txId, $userId]);

        $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id) VALUES (?, ?, ?, ?)");
        $logStmt->execute([$userId, "Deleted customer transaction {$tx['reference_no']}", 'customer_transactions', $txId]);

        $_SESSION['flash_success'] = "Transaction {$tx['reference_no']} deleted.";
        header("Location: " . BASE_URL . "transactions/index.php");
        exit;
    }

} catch (\RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] = $e->getMessage();
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Transaction Action Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "A database error occurred while processing the transaction.";
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}

header("Location: " . BASE_URL . "transactions/index.php");
exit;
