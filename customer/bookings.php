<?php
// customer/bookings.php
$pageTitle = 'My Service Bookings';
require_once __DIR__ . '/../includes/header.php';
requireCustomer();

use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

$customerId = (int) $_SESSION['user_id'];
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$bookings = [];

try {
    $pdo = Database::getInstance();
    $sql = "
        SELECT sb.*, u.full_name AS shop_name,
               ct.reference_no AS invoice_ref, ct.payment_status AS invoice_status
        FROM service_bookings sb
        JOIN users u ON sb.shop_owner_id = u.id
        LEFT JOIN customer_transactions ct ON sb.transaction_id = ct.id
        WHERE sb.customer_id = ?
    ";
    $params = [$customerId];

    if ($statusFilter !== '' && in_array($statusFilter, BookingWorkflow::STATUSES, true)) {
        $sql .= " AND sb.status = ?";
        $params[] = $statusFilter;
    }

    $sql .= " ORDER BY sb.preferred_date DESC, sb.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Customer Bookings List Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">My Bookings &amp; Service Tracking</h1>
        <p class="text-muted small mb-0">Monitor all your upcoming appointments and active shop service progress.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>customer/book.php" class="btn btn-primary shadow-sm">
        <i class="bi bi-calendar-plus me-1"></i> New Booking
    </a>
</div>

<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-auto"><label for="status" class="fw-medium text-muted">Filter by Status:</label></div>
            <div class="col-md-4">
                <select class="form-select" id="status" name="status" onchange="this.form.submit()">
                    <option value="">All Bookings</option>
                    <?php foreach (BookingWorkflow::STATUSES as $st): ?>
                        <option value="<?php echo $st; ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($bookings)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-calendar2-x fs-1 d-block mb-3 opacity-50"></i>
                <p class="mb-3">No bookings found for this filter.</p>
                <a href="<?php echo BASE_URL; ?>customer/book.php" class="btn btn-primary">Book a Service</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Code</th>
                            <th>Service &amp; Vehicle</th>
                            <th>Shop</th>
                            <th>Schedule</th>
                            <th>Est. / Final Cost</th>
                            <th>Progress</th>
                            <th>Status</th>
                            <th class="text-end pe-4">Track</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bookings as $b): ?>
                            <?php $badge = BookingWorkflow::statusBadgeClass($b['status']); ?>
                            <tr>
                                <td class="ps-4 fw-semibold text-dark"><?php echo htmlspecialchars($b['booking_code']); ?></td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($b['service_type']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($b['vehicle_make'] . ' ' . $b['vehicle_model'] . ' (' . $b['plate_number'] . ')'); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($b['shop_name']); ?></td>
                                <td>
                                    <div><?php echo date('M d, Y', strtotime($b['preferred_date'])); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars(BookingWorkflow::TIME_SLOTS[$b['preferred_time']] ?? $b['preferred_time']); ?></div>
                                </td>
                                <td>
                                    <?php if ($b['final_cost'] !== null): ?>
                                        <span class="fw-bold text-success">₱<?php echo number_format((float) $b['final_cost'], 2); ?></span>
                                    <?php elseif ($b['estimated_cost'] !== null): ?>
                                        <span class="text-muted">Est. ₱<?php echo number_format((float) $b['estimated_cost'], 2); ?></span>
                                    <?php else: ?>
                                        <span class="text-muted small">Pending quote</span>
                                    <?php endif; ?>
                                    <?php if (!empty($b['invoice_status'])): ?>
                                        <div>
                                            <span class="badge <?php echo TransactionCalculator::statusBadgeClass($b['invoice_status']); ?> rounded-pill" style="font-size: 0.7rem;">
                                                Invoice: <?php echo htmlspecialchars($b['invoice_status']); ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td style="min-width: 130px;">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height: 8px;">
                                            <div class="progress-bar bg-primary" style="width: <?php echo (int) $b['progress_percent']; ?>%;"></div>
                                        </div>
                                        <small class="fw-semibold text-muted"><?php echo (int) $b['progress_percent']; ?>%</small>
                                    </div>
                                </td>
                                <td><span class="badge <?php echo $badge; ?> rounded-pill px-3"><?php echo htmlspecialchars($b['status']); ?></span></td>
                                <td class="text-end pe-4 text-nowrap">
                                    <?php if (in_array($b['status'], ['Completed', 'Cancelled'], true)): ?>
                                        <a href="<?php echo BASE_URL; ?>customer/book.php?rebook=<?php echo (int) $b['id']; ?>" class="btn btn-sm btn-outline-secondary me-1" title="Book this service again">
                                            <i class="bi bi-arrow-repeat"></i>
                                        </a>
                                    <?php endif; ?>
                                    <a href="<?php echo BASE_URL; ?>customer/track.php?id=<?php echo (int) $b['id']; ?>" class="btn btn-sm btn-primary">
                                        <i class="bi bi-broadcast me-1"></i> Track
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
