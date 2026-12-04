<?php
// bookings/manage.php (Shop Owner Booking Job Card & Live Progress Updater)
$pageTitle = 'Manage Service Booking';
require_once __DIR__ . '/../includes/header.php';
requireUser();

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

$ownerId = (int) $_SESSION['user_id'];
$bookingId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : 0;

if ($bookingId <= 0) {
    $_SESSION['flash_error'] = "Invalid booking ID.";
    header("Location: " . BASE_URL . "bookings/index.php");
    exit;
}

$booking = null;
$updates = [];
$linkedTx = null;

try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("
        SELECT sb.*, c.full_name AS customer_name, c.email AS customer_email, c.phone AS customer_phone
        FROM service_bookings sb
        JOIN users c ON sb.customer_id = c.id
        WHERE sb.id = ? AND sb.shop_owner_id = ?
    ");
    $stmt->execute([$bookingId, $ownerId]);
    $booking = $stmt->fetch() ?: null;

    if (!$booking) {
        $_SESSION['flash_error'] = "Booking not found or permission denied.";
        header("Location: " . BASE_URL . "bookings/index.php");
        exit;
    }

    $uStmt = $pdo->prepare("
        SELECT sbu.*, u.full_name AS updated_by_name
        FROM service_booking_updates sbu
        LEFT JOIN users u ON sbu.updated_by_user_id = u.id
        WHERE sbu.booking_id = ?
        ORDER BY sbu.created_at DESC, sbu.id DESC
    ");
    $uStmt->execute([$bookingId]);
    $updates = $uStmt->fetchAll();

    if (!empty($booking['transaction_id'])) {
        $txStmt = $pdo->prepare("SELECT * FROM customer_transactions WHERE id = ? AND user_id = ? LIMIT 1");
        $txStmt->execute([(int) $booking['transaction_id'], $ownerId]);
        $linkedTx = $txStmt->fetch() ?: null;
    }

} catch (PDOException $e) {
    error_log("Shop Booking Manage Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load booking.";
    header("Location: " . BASE_URL . "bookings/index.php");
    exit;
}

$badgeClass = BookingWorkflow::statusBadgeClass($booking['status']);
$nextStage = BookingWorkflow::nextStage($booking['status']);
$isTerminal = in_array($booking['status'], ['Completed', 'Cancelled'], true);
$allowedStatuses = BookingWorkflow::allowedOwnerStatuses($booking['status']);
$estCompletionInput = !empty($booking['estimated_completion'])
    ? date('Y-m-d\TH:i', strtotime($booking['estimated_completion']))
    : '';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Manage Booking <?php echo htmlspecialchars($booking['booking_code']); ?></h1>
        <span class="badge <?php echo $badgeClass; ?> rounded-pill px-3 mt-1"><?php echo htmlspecialchars($booking['status']); ?> (<?php echo (int) $booking['progress_percent']; ?>%)</span>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($nextStage !== null): ?>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST" class="d-inline">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="quick_advance">
                <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                <input type="hidden" name="return_to" value="manage">
                <button type="submit" class="btn btn-primary shadow-sm">
                    <i class="bi bi-fast-forward-fill me-1"></i> Advance to <?php echo htmlspecialchars($nextStage); ?> (<?php echo BookingWorkflow::progressForStatus($nextStage); ?>%)
                </button>
            </form>
        <?php endif; ?>
        <?php if (!empty($booking['transaction_id'])): ?>
            <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $booking['transaction_id']; ?>" class="btn btn-success">
                <i class="bi bi-receipt me-1"></i> View Linked Invoice
            </a>
        <?php elseif ($booking['status'] !== 'Cancelled'): ?>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST" class="d-inline">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="create_transaction">
                <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                <button type="submit" class="btn btn-success">
                    <i class="bi bi-receipt-cutoff me-1"></i> Generate Customer Invoice
                </button>
            </form>
        <?php endif; ?>
        <a href="<?php echo BASE_URL; ?>bookings/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Back to Bookings
        </a>
    </div>
</div>

<div class="row g-4">
    <!-- Left Column: Update Progress Form + Timeline -->
    <div class="col-lg-8">
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-sliders me-2 text-primary"></i>Update Live Service Progress</h6>
            </div>
            <div class="card-body p-4">
                <?php if ($isTerminal): ?>
                    <div class="alert <?php echo $booking['status'] === 'Completed' ? 'alert-success' : 'alert-danger'; ?> mb-0">
                        <i class="bi <?php echo BookingWorkflow::stageIcon($booking['status']); ?> me-2"></i>
                        This booking is marked <strong><?php echo htmlspecialchars($booking['status']); ?></strong> and its service stage is locked.
                    </div>
                <?php else: ?>
                <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="update_progress">
                    <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">

                    <div class="row mb-3">
                        <div class="col-md-6 mb-3">
                            <label for="status" class="form-label fw-medium">Service Stage <span class="text-danger">*</span></label>
                            <select class="form-select" id="status" name="status" required>
                                <?php foreach ($allowedStatuses as $st): ?>
                                    <option value="<?php echo $st; ?>" <?php echo $booking['status'] === $st ? 'selected' : ''; ?>>
                                        <?php echo $st; ?> (<?php echo BookingWorkflow::progressForStatus($st); ?>%)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="estimated_completion" class="form-label fw-medium">Estimated Completion</label>
                            <input type="datetime-local" class="form-control" id="estimated_completion" name="estimated_completion" value="<?php echo htmlspecialchars($estCompletionInput); ?>">
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6 mb-3">
                            <label for="estimated_cost" class="form-label fw-medium">Estimated Cost (₱)</label>
                            <input type="number" class="form-control" id="estimated_cost" name="estimated_cost" min="0" step="0.01" value="<?php echo $booking['estimated_cost'] !== null ? htmlspecialchars((string) $booking['estimated_cost']) : ''; ?>" placeholder="0.00">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="final_cost" class="form-label fw-medium">Final Cost (₱)</label>
                            <input type="number" class="form-control" id="final_cost" name="final_cost" min="0" step="0.01" value="<?php echo $booking['final_cost'] !== null ? htmlspecialchars((string) $booking['final_cost']) : ''; ?>" placeholder="0.00">
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="update_note" class="form-label fw-medium">Progress Update Note (Visible to Customer)</label>
                        <textarea class="form-control" id="update_note" name="update_note" rows="3" placeholder="e.g., Vehicle checked in, draining old oil and replacing oil filter..."></textarea>
                    </div>

                    <div class="d-flex justify-content-end">
                        <button type="submit" class="btn btn-primary px-4">
                            <i class="bi bi-send me-1"></i> Save &amp; Notify Customer
                        </button>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Timeline -->
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-activity me-2 text-primary"></i>Status History</h6>
            </div>
            <div class="card-body p-4">
                <div class="list-group list-group-flush">
                    <?php foreach ($updates as $u): ?>
                        <div class="list-group-item px-0 py-3">
                            <div class="d-flex justify-content-between mb-1">
                                <div>
                                    <span class="badge <?php echo BookingWorkflow::statusBadgeClass($u['status']); ?> rounded-pill me-2"><?php echo htmlspecialchars($u['status']); ?></span>
                                    <small class="fw-semibold text-primary"><?php echo (int) $u['progress_percent']; ?>%</small>
                                </div>
                                <small class="text-muted"><?php echo date('M d, Y g:i A', strtotime($u['created_at'])); ?></small>
                            </div>
                            <?php if (!empty($u['note'])): ?>
                                <p class="small mb-1 text-dark"><?php echo nl2br(htmlspecialchars($u['note'])); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($u['updated_by_name'])): ?>
                                <small class="text-muted">By <?php echo htmlspecialchars($u['updated_by_name']); ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Column: Customer & Vehicle Card -->
    <div class="col-lg-4">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark">Customer &amp; Vehicle</h6>
            </div>
            <div class="card-body">
                <ul class="list-group list-group-flush small">
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Customer</span>
                        <strong class="text-dark"><?php echo htmlspecialchars($booking['customer_name']); ?></strong>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Email</span>
                        <span><?php echo htmlspecialchars($booking['customer_email']); ?></span>
                    </li>
                    <?php if (!empty($booking['customer_phone'])): ?>
                        <li class="list-group-item px-0 d-flex justify-content-between">
                            <span class="text-muted">Phone</span>
                            <span><?php echo htmlspecialchars($booking['customer_phone']); ?></span>
                        </li>
                    <?php endif; ?>
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Service</span>
                        <strong class="text-dark"><?php echo htmlspecialchars($booking['service_type']); ?></strong>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Vehicle</span>
                        <span><?php echo htmlspecialchars(trim(($booking['vehicle_year'] ?? '') . ' ' . $booking['vehicle_make'] . ' ' . $booking['vehicle_model'])); ?></span>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Plate No.</span>
                        <span class="fw-semibold"><?php echo htmlspecialchars($booking['plate_number']); ?></span>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between border-bottom-0">
                        <span class="text-muted">Preferred Slot</span>
                        <span><?php echo date('M d, Y', strtotime($booking['preferred_date'])); ?> · <?php echo htmlspecialchars(BookingWorkflow::TIME_SLOTS[$booking['preferred_time']] ?? $booking['preferred_time']); ?></span>
                    </li>
                </ul>

                <?php if (!empty($booking['customer_notes'])): ?>
                    <div class="border-top pt-3 mt-2">
                        <div class="small text-muted fw-semibold mb-1">Customer Request / Notes</div>
                        <p class="small mb-0 text-dark"><?php echo nl2br(htmlspecialchars($booking['customer_notes'])); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($linkedTx): ?>
            <?php
                $txBalance = TransactionCalculator::calculateBalance((float) $linkedTx['amount'], (float) $linkedTx['amount_paid'], $linkedTx['payment_status']);
            ?>
            <div class="card shadow-sm border-0 mt-4">
                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-receipt-cutoff text-success me-2"></i>Linked Invoice</h6>
                    <span class="badge <?php echo TransactionCalculator::statusBadgeClass($linkedTx['payment_status']); ?> rounded-pill">
                        <?php echo htmlspecialchars($linkedTx['payment_status']); ?>
                    </span>
                </div>
                <div class="card-body">
                    <ul class="list-group list-group-flush small mb-3">
                        <li class="list-group-item px-0 d-flex justify-content-between">
                            <span class="text-muted">Reference</span>
                            <strong class="text-dark"><?php echo htmlspecialchars($linkedTx['reference_no']); ?></strong>
                        </li>
                        <li class="list-group-item px-0 d-flex justify-content-between">
                            <span class="text-muted">Total Billed</span>
                            <span class="fw-semibold">₱<?php echo number_format((float) $linkedTx['amount'], 2); ?></span>
                        </li>
                        <li class="list-group-item px-0 d-flex justify-content-between">
                            <span class="text-muted">Paid</span>
                            <span class="text-success fw-semibold">₱<?php echo number_format((float) $linkedTx['amount_paid'], 2); ?></span>
                        </li>
                        <li class="list-group-item px-0 d-flex justify-content-between border-bottom-0">
                            <span class="text-muted">Balance</span>
                            <strong class="<?php echo $txBalance > 0 ? 'text-danger' : 'text-success'; ?>">₱<?php echo number_format($txBalance, 2); ?></strong>
                        </li>
                    </ul>
                    <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $linkedTx['id']; ?>" class="btn btn-outline-success btn-sm w-100">
                        <i class="bi bi-cash-coin me-1"></i> <?php echo $txBalance > 0 ? 'Record Payment / View Invoice' : 'View Paid Receipt'; ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
