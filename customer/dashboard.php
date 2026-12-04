<?php
// customer/dashboard.php
$pageTitle = 'Customer Dashboard';
require_once __DIR__ . '/../includes/header.php';
requireCustomer();

use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

$customerId = (int) $_SESSION['user_id'];
$stats = ['active' => 0, 'ready' => 0, 'completed' => 0, 'total' => 0];
$activeBooking = null;
$recentBookings = [];

try {
    $pdo = Database::getInstance();

    $sStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status IN ('Pending','Confirmed','Checked In','In Progress','Quality Check','Ready for Pickup') THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN status = 'Ready for Pickup' THEN 1 ELSE 0 END) AS ready,
            SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed
        FROM service_bookings
        WHERE customer_id = ?
    ");
    $sStmt->execute([$customerId]);
    $row = $sStmt->fetch();
    if ($row) {
        $stats = [
            'active'    => (int) ($row['active'] ?? 0),
            'ready'     => (int) ($row['ready'] ?? 0),
            'completed' => (int) ($row['completed'] ?? 0),
            'total'     => (int) ($row['total'] ?? 0),
        ];
    }

    // Most recent active booking for prominent live tracker card
    $aStmt = $pdo->prepare("
        SELECT sb.*, u.full_name AS shop_name
        FROM service_bookings sb
        JOIN users u ON sb.shop_owner_id = u.id
        WHERE sb.customer_id = ? AND sb.status NOT IN ('Completed', 'Cancelled')
        ORDER BY sb.updated_at DESC, sb.id DESC
        LIMIT 1
    ");
    $aStmt->execute([$customerId]);
    $activeBooking = $aStmt->fetch() ?: null;

    // Recent bookings list
    $rStmt = $pdo->prepare("
        SELECT sb.*, u.full_name AS shop_name, ct.payment_status AS invoice_status
        FROM service_bookings sb
        JOIN users u ON sb.shop_owner_id = u.id
        LEFT JOIN customer_transactions ct ON sb.transaction_id = ct.id
        WHERE sb.customer_id = ?
        ORDER BY sb.created_at DESC
        LIMIT 6
    ");
    $rStmt->execute([$customerId]);
    $recentBookings = $rStmt->fetchAll();

} catch (PDOException $e) {
    error_log("Customer Dashboard Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Welcome, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Customer'); ?>!</h1>
        <p class="text-muted small mb-0">Book vehicle services in advance and monitor real-time shop progress.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>customer/book.php" class="btn btn-primary shadow-sm">
        <i class="bi bi-calendar-plus me-1"></i> Book a Service
    </a>
</div>

<!-- KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card bg-primary text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Active Bookings</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['active']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-wrench-adjustable"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-warning text-dark h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Ready for Pickup</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['ready']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-bell-fill"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Completed</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['completed']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-check-circle"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-info text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Bookings</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['total']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-calendar2-check"></i></div>
            </div>
        </div>
    </div>
</div>

<!-- Quick Track by Code -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3">
        <form action="<?php echo BASE_URL; ?>customer/track.php" method="GET" class="row g-2 align-items-center">
            <div class="col-md-3">
                <label for="code" class="fw-semibold text-dark mb-0"><i class="bi bi-search me-1 text-primary"></i> Track by Booking Code:</label>
            </div>
            <div class="col-md-7">
                <input type="text" class="form-control" id="code" name="code" placeholder="Enter booking code (e.g., BK-20261204-A1B2C3)" required>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">Track Live</button>
            </div>
        </form>
    </div>
</div>

<!-- Highlighted Active Service Progress -->
<?php if ($activeBooking): ?>
    <?php $activeBadge = BookingWorkflow::statusBadgeClass($activeBooking['status']); ?>
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <span class="badge bg-primary me-2">LIVE TRACKER</span>
                <strong class="text-dark"><?php echo htmlspecialchars($activeBooking['booking_code']); ?></strong>
                <span class="text-muted ms-2 small"><?php echo htmlspecialchars($activeBooking['service_type']); ?> — <?php echo htmlspecialchars($activeBooking['vehicle_make'] . ' ' . $activeBooking['vehicle_model'] . ' (' . $activeBooking['plate_number'] . ')'); ?></span>
            </div>
            <a href="<?php echo BASE_URL; ?>customer/track.php?id=<?php echo (int) $activeBooking['id']; ?>" class="btn btn-sm btn-outline-primary">
                View Full Timeline <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div>
                    <span class="badge <?php echo $activeBadge; ?> rounded-pill px-3 py-2"><?php echo htmlspecialchars($activeBooking['status']); ?></span>
                    <span class="text-muted small ms-2">Shop: <strong><?php echo htmlspecialchars($activeBooking['shop_name']); ?></strong></span>
                </div>
                <span class="fw-bold text-primary fs-5"><?php echo (int) $activeBooking['progress_percent']; ?>%</span>
            </div>
            <div class="progress mb-3" style="height: 12px;">
                <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary" role="progressbar" style="width: <?php echo (int) $activeBooking['progress_percent']; ?>%;" aria-valuenow="<?php echo (int) $activeBooking['progress_percent']; ?>" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
            <?php if (!empty($activeBooking['owner_notes'])): ?>
                <div class="small text-muted"><i class="bi bi-chat-left-text me-1"></i> Latest shop update: <?php echo htmlspecialchars($activeBooking['owner_notes']); ?></div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Recent Bookings Table -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 fw-bold text-dark">Recent Service Bookings</h6>
        <a href="<?php echo BASE_URL; ?>customer/bookings.php" class="btn btn-sm btn-outline-primary">View All</a>
    </div>
    <div class="card-body p-0">
        <?php if (empty($recentBookings)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-calendar-plus fs-1 d-block mb-3 opacity-50"></i>
                <h5 class="fw-semibold text-dark">No service bookings yet</h5>
                <p class="mb-3">Schedule your first maintenance appointment in advance and track every stage from check-in to pickup.</p>
                <a href="<?php echo BASE_URL; ?>customer/book.php" class="btn btn-primary">Book a Service Now</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Booking Code</th>
                            <th>Service &amp; Vehicle</th>
                            <th>Shop</th>
                            <th>Appointment</th>
                            <th>Progress</th>
                            <th>Status</th>
                            <th class="text-end pe-4">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentBookings as $b): ?>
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
                                <td style="min-width: 130px;">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height: 8px;">
                                            <div class="progress-bar bg-primary" style="width: <?php echo (int) $b['progress_percent']; ?>%;"></div>
                                        </div>
                                        <small class="text-muted fw-semibold"><?php echo (int) $b['progress_percent']; ?>%</small>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge <?php echo $badge; ?> rounded-pill px-3"><?php echo htmlspecialchars($b['status']); ?></span>
                                    <?php if (!empty($b['invoice_status'])): ?>
                                        <div class="mt-1">
                                            <span class="badge <?php echo TransactionCalculator::statusBadgeClass($b['invoice_status']); ?> rounded-pill" style="font-size: 0.7rem;">
                                                Invoice: <?php echo htmlspecialchars($b['invoice_status']); ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-4 text-nowrap">
                                    <?php if (in_array($b['status'], ['Completed', 'Cancelled'], true)): ?>
                                        <a href="<?php echo BASE_URL; ?>customer/book.php?rebook=<?php echo (int) $b['id']; ?>" class="btn btn-sm btn-outline-secondary me-1" title="Book Again">
                                            <i class="bi bi-arrow-repeat"></i>
                                        </a>
                                    <?php endif; ?>
                                    <a href="<?php echo BASE_URL; ?>customer/track.php?id=<?php echo (int) $b['id']; ?>" class="btn btn-sm btn-outline-primary">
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
