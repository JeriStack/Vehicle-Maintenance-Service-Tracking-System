<?php
// customer/track.php
$pageTitle = 'Track Service Progress';
require_once __DIR__ . '/../includes/header.php';
requireCustomer();

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;

$customerId = (int) $_SESSION['user_id'];
$bookingId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : 0;
$codeQuery = trim((string) ($_GET['code'] ?? ''));

$booking = null;
$updates = [];

try {
    $pdo = Database::getInstance();

    if ($bookingId > 0) {
        $stmt = $pdo->prepare("
            SELECT sb.*, u.full_name AS shop_name, u.email AS shop_email, u.phone AS shop_phone
            FROM service_bookings sb
            JOIN users u ON sb.shop_owner_id = u.id
            WHERE sb.id = ? AND sb.customer_id = ?
        ");
        $stmt->execute([$bookingId, $customerId]);
        $booking = $stmt->fetch() ?: null;
    } elseif ($codeQuery !== '') {
        $stmt = $pdo->prepare("
            SELECT sb.*, u.full_name AS shop_name, u.email AS shop_email, u.phone AS shop_phone
            FROM service_bookings sb
            JOIN users u ON sb.shop_owner_id = u.id
            WHERE sb.booking_code = ? AND sb.customer_id = ?
        ");
        $stmt->execute([$codeQuery, $customerId]);
        $booking = $stmt->fetch() ?: null;
    }

    if (!$booking) {
        $_SESSION['flash_error'] = "Booking not found. Please check your booking code.";
        header("Location: " . BASE_URL . "customer/bookings.php");
        exit;
    }

    $uStmt = $pdo->prepare("
        SELECT sbu.*, u.full_name AS updated_by_name
        FROM service_booking_updates sbu
        LEFT JOIN users u ON sbu.updated_by_user_id = u.id
        WHERE sbu.booking_id = ?
        ORDER BY sbu.created_at DESC, sbu.id DESC
    ");
    $uStmt->execute([(int) $booking['id']]);
    $updates = $uStmt->fetchAll();

} catch (PDOException $e) {
    error_log("Customer Track Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load tracking details.";
    header("Location: " . BASE_URL . "customer/bookings.php");
    exit;
}

$currentIdx = BookingWorkflow::stageIndex($booking['status']);
$badgeClass = BookingWorkflow::statusBadgeClass($booking['status']);
$stages = array_keys(BookingWorkflow::PROGRESS_STAGES);
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Live Service Tracker</h1>
        <small class="text-muted">Booking Code: <strong><?php echo htmlspecialchars($booking['booking_code']); ?></strong></small>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-primary" onclick="window.location.reload()">
            <i class="bi bi-arrow-clockwise me-1"></i> Refresh Status
        </button>
        <a href="<?php echo BASE_URL; ?>customer/bookings.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> My Bookings
        </a>
    </div>
</div>

<!-- Visual Step Progress Tracker -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <span class="badge <?php echo $badgeClass; ?> rounded-pill px-3 py-2 fs-6">
                    <i class="bi <?php echo BookingWorkflow::stageIcon($booking['status']); ?> me-1"></i>
                    <?php echo htmlspecialchars($booking['status']); ?>
                </span>
                <?php if (!empty($booking['estimated_completion'])): ?>
                    <span class="text-muted small">
                        <i class="bi bi-clock me-1"></i> Est. Completion: <strong><?php echo date('M d, Y g:i A', strtotime($booking['estimated_completion'])); ?></strong>
                    </span>
                <?php endif; ?>
            </div>
            <div class="fw-bold text-primary fs-4"><?php echo (int) $booking['progress_percent']; ?>%</div>
        </div>

        <div class="progress mb-4" style="height: 14px;">
            <div class="progress-bar <?php echo $booking['status'] === 'Cancelled' ? 'bg-danger' : ($booking['status'] === 'Completed' ? 'bg-success' : 'progress-bar-striped progress-bar-animated bg-primary'); ?>"
                 role="progressbar"
                 style="width: <?php echo (int) $booking['progress_percent']; ?>%;"
                 aria-valuenow="<?php echo (int) $booking['progress_percent']; ?>"
                 aria-valuemin="0"
                 aria-valuemax="100"></div>
        </div>

        <?php if ($booking['status'] === 'Cancelled'): ?>
            <div class="alert alert-danger mb-0">
                <i class="bi bi-x-circle-fill me-2"></i> This service booking has been cancelled.
            </div>
        <?php else: ?>
            <div class="row g-2 text-center">
                <?php foreach ($stages as $idx => $stageName): ?>
                    <?php
                        $isDone = $currentIdx >= $idx;
                        $isCurrent = $currentIdx === $idx;
                    ?>
                    <div class="col-6 col-md">
                        <div class="p-2 rounded border <?php echo $isCurrent ? 'border-primary bg-light fw-bold' : ($isDone ? 'border-success' : ''); ?>">
                            <div class="fs-5 <?php echo $isCurrent ? 'text-primary' : ($isDone ? 'text-success' : 'text-muted opacity-50'); ?>">
                                <i class="bi <?php echo $isDone && !$isCurrent ? 'bi-check-circle-fill' : BookingWorkflow::stageIcon($stageName); ?>"></i>
                            </div>
                            <div class="small <?php echo $isDone ? 'text-dark' : 'text-muted'; ?>" style="font-size: 0.78rem;">
                                <?php echo htmlspecialchars($stageName); ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <!-- Timeline Updates -->
    <div class="col-lg-8">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-activity me-2 text-primary"></i>Progress Timeline</h6>
            </div>
            <div class="card-body p-4">
                <?php if (empty($updates)): ?>
                    <p class="text-muted mb-0">No status updates logged yet.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($updates as $u): ?>
                            <div class="list-group-item px-0 py-3">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <div>
                                        <span class="badge <?php echo BookingWorkflow::statusBadgeClass($u['status']); ?> rounded-pill me-2"><?php echo htmlspecialchars($u['status']); ?></span>
                                        <span class="small fw-semibold text-primary"><?php echo (int) $u['progress_percent']; ?>%</span>
                                    </div>
                                    <small class="text-muted"><?php echo date('M d, Y g:i A', strtotime($u['created_at'])); ?></small>
                                </div>
                                <?php if (!empty($u['note'])): ?>
                                    <p class="mb-1 text-dark small"><?php echo nl2br(htmlspecialchars($u['note'])); ?></p>
                                <?php endif; ?>
                                <?php if (!empty($u['updated_by_name'])): ?>
                                    <small class="text-muted">Updated by <?php echo htmlspecialchars($u['updated_by_name']); ?></small>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Booking Details Sidebar -->
    <div class="col-lg-4">
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark">Appointment Details</h6>
            </div>
            <div class="card-body">
                <ul class="list-group list-group-flush small">
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Shop</span>
                        <strong class="text-dark"><?php echo htmlspecialchars($booking['shop_name']); ?></strong>
                    </li>
                    <?php if (!empty($booking['shop_phone'])): ?>
                        <li class="list-group-item px-0 d-flex justify-content-between">
                            <span class="text-muted">Shop Contact</span>
                            <span><?php echo htmlspecialchars($booking['shop_phone']); ?></span>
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
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Scheduled</span>
                        <span><?php echo date('M d, Y', strtotime($booking['preferred_date'])); ?> · <?php echo htmlspecialchars(BookingWorkflow::TIME_SLOTS[$booking['preferred_time']] ?? $booking['preferred_time']); ?></span>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between">
                        <span class="text-muted">Estimated Cost</span>
                        <span><?php echo $booking['estimated_cost'] !== null ? '₱' . number_format((float) $booking['estimated_cost'], 2) : 'Pending quote'; ?></span>
                    </li>
                    <li class="list-group-item px-0 d-flex justify-content-between border-bottom-0">
                        <span class="text-muted">Final Cost</span>
                        <strong class="text-success"><?php echo $booking['final_cost'] !== null ? '₱' . number_format((float) $booking['final_cost'], 2) : '—'; ?></strong>
                    </li>
                </ul>

                <?php if (!empty($booking['customer_notes'])): ?>
                    <div class="border-top pt-3 mt-2">
                        <div class="small text-muted fw-semibold mb-1">Your Notes</div>
                        <p class="small mb-0 text-dark"><?php echo nl2br(htmlspecialchars($booking['customer_notes'])); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (BookingWorkflow::canCustomerCancel($booking['status'])): ?>
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <button type="button" class="btn btn-outline-danger w-100" data-bs-toggle="modal" data-bs-target="#cancelBookingModal">
                        <i class="bi bi-x-circle me-1"></i> Cancel Booking
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (BookingWorkflow::canCustomerCancel($booking['status'])): ?>
<div class="modal fade" id="cancelBookingModal" tabindex="-1" aria-labelledby="cancelBookingModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold text-danger" id="cancelBookingModalLabel">Cancel Service Booking</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST">
                <div class="modal-body p-4">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="cancel_booking">
                    <input type="hidden" name="booking_id" value="<?php echo (int) $booking['id']; ?>">
                    <p>Are you sure you want to cancel booking <strong><?php echo htmlspecialchars($booking['booking_code']); ?></strong>?</p>
                    <div class="mb-0">
                        <label for="cancel_reason" class="form-label fw-medium">Reason <span class="text-muted small">(Optional)</span></label>
                        <input type="text" class="form-control" id="cancel_reason" name="cancel_reason" maxlength="255" placeholder="e.g., Rescheduling to next week">
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep Booking</button>
                    <button type="submit" class="btn btn-danger">Confirm Cancellation</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
