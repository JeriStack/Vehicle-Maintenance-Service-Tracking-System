<?php
// bookings/index.php (Shop Owner Incoming Customer Bookings)
$pageTitle = 'Customer Service Bookings';
require_once __DIR__ . '/../includes/header.php';
requireUser();

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

$ownerId = (int) $_SESSION['user_id'];
$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));

$stats = ['pending' => 0, 'active' => 0, 'ready' => 0, 'completed' => 0];
$bookings = [];

try {
    $pdo = Database::getInstance();

    $sStmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status IN ('Confirmed','Checked In','In Progress','Quality Check') THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN status = 'Ready for Pickup' THEN 1 ELSE 0 END) AS ready,
            SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed
        FROM service_bookings
        WHERE shop_owner_id = ?
    ");
    $sStmt->execute([$ownerId]);
    $row = $sStmt->fetch();
    if ($row) {
        $stats = [
            'pending'   => (int) ($row['pending'] ?? 0),
            'active'    => (int) ($row['active'] ?? 0),
            'ready'     => (int) ($row['ready'] ?? 0),
            'completed' => (int) ($row['completed'] ?? 0),
        ];
    }

    $sql = "
        SELECT sb.*, c.full_name AS customer_name, c.phone AS customer_phone, c.email AS customer_email,
               ct.reference_no AS invoice_ref, ct.payment_status AS invoice_status
        FROM service_bookings sb
        JOIN users c ON sb.customer_id = c.id
        LEFT JOIN customer_transactions ct ON sb.transaction_id = ct.id
        WHERE sb.shop_owner_id = ?
    ";
    $params = [$ownerId];

    if ($search !== '') {
        $sql .= " AND (sb.booking_code LIKE ? OR c.full_name LIKE ? OR sb.plate_number LIKE ? OR sb.service_type LIKE ?)";
        $like = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    if ($statusFilter !== '' && in_array($statusFilter, BookingWorkflow::STATUSES, true)) {
        $sql .= " AND sb.status = ?";
        $params[] = $statusFilter;
    }

    $sql .= " ORDER BY FIELD(sb.status, 'Pending','Confirmed','Checked In','In Progress','Quality Check','Ready for Pickup','Completed','Cancelled'), sb.preferred_date ASC, sb.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Shop Bookings Index Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    echo '<div class="alert alert-danger">Failed to load customer bookings.</div>';
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Customer Service Bookings</h1>
        <p class="text-muted small mb-0">Confirm advance bookings, update live repair progress, and bill customers upon completion.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>transactions/index.php" class="btn btn-outline-primary shadow-sm">
        <i class="bi bi-receipt-cutoff me-1"></i> Customer Transactions
    </a>
</div>

<!-- KPI Summary -->
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card bg-secondary text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Pending Requests</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['pending']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-clock-history"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-primary text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">In Shop / Active</h6>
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
</div>

<!-- Filters -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label for="q" class="form-label small text-muted mb-1">Search Code, Customer, Plate, or Service</label>
                <input type="text" class="form-control" id="q" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="BK-..., customer name, plate...">
            </div>
            <div class="col-md-4">
                <label for="status" class="form-label small text-muted mb-1">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (BookingWorkflow::STATUSES as $st): ?>
                        <option value="<?php echo $st; ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filter</button>
                <a href="<?php echo BASE_URL; ?>bookings/index.php" class="btn btn-outline-secondary" title="Reset"><i class="bi bi-arrow-counterclockwise"></i></a>
            </div>
        </form>
    </div>
</div>

<!-- Bookings Table -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($bookings)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-calendar2-check fs-1 d-block mb-3 opacity-50"></i>
                <h5 class="fw-semibold text-dark">No customer bookings yet</h5>
                <p class="mb-0">When customers book a service with your shop, their appointments will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Code / Schedule</th>
                            <th>Customer</th>
                            <th>Service &amp; Vehicle</th>
                            <th>Progress</th>
                            <th>Status</th>
                            <th>Billing</th>
                            <th class="text-end pe-4">Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bookings as $b): ?>
                            <?php $badge = BookingWorkflow::statusBadgeClass($b['status']); ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-semibold text-dark"><?php echo htmlspecialchars($b['booking_code']); ?></div>
                                    <div class="small text-muted"><?php echo date('M d, Y', strtotime($b['preferred_date'])); ?> · <?php echo htmlspecialchars(BookingWorkflow::TIME_SLOTS[$b['preferred_time']] ?? $b['preferred_time']); ?></div>
                                </td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($b['customer_name']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($b['customer_phone'] ?: $b['customer_email']); ?></div>
                                </td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($b['service_type']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($b['vehicle_make'] . ' ' . $b['vehicle_model'] . ' (' . $b['plate_number'] . ')'); ?></div>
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
                                <td>
                                    <?php if (!empty($b['invoice_ref'])): ?>
                                        <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $b['transaction_id']; ?>" class="badge <?php echo TransactionCalculator::statusBadgeClass($b['invoice_status']); ?> rounded-pill text-decoration-none">
                                            <?php echo htmlspecialchars($b['invoice_status']); ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="small text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-4 text-nowrap">
                                    <?php if ($b['status'] === 'Pending'): ?>
                                        <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST" class="d-inline me-1">
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="action" value="quick_advance">
                                            <input type="hidden" name="booking_id" value="<?php echo (int) $b['id']; ?>">
                                            <input type="hidden" name="return_to" value="index">
                                            <button type="submit" class="btn btn-sm btn-success" title="Confirm Booking">
                                                <i class="bi bi-check-lg"></i> Confirm
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <a href="<?php echo BASE_URL; ?>bookings/manage.php?id=<?php echo (int) $b['id']; ?>" class="btn btn-sm btn-primary">
                                        <i class="bi bi-sliders me-1"></i> Update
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
