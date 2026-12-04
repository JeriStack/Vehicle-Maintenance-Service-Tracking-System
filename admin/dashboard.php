<?php
// admin/dashboard.php
$pageTitle = 'Admin Dashboard';
require_once __DIR__ . '/../includes/header.php';
requireAdmin();

use VMS\Services\BookingWorkflow;

$roleCounts = ['user' => 0, 'customer' => 0, 'admin' => 0];
$activeBookings = 0;
$pendingBookings = 0;
$customerRevenueCollected = 0.0;
$recentBookings = [];
$totalUsers = 0;
$totalVehicles = 0;
$totalServices = 0;
$completedServices = 0;
$upcomingServices = 0;
$overdueServices = 0;
$totalCost = 0.0;
$recentServices = [];
$recentUsers = [];

try {
    $pdo = Database::getInstance();
    
    // Total Users + Role Breakdown
    $stmt = $pdo->prepare("SELECT role, COUNT(*) AS cnt FROM users GROUP BY role");
    $stmt->execute();
    foreach ($stmt->fetchAll() as $r) {
        $roleCounts[$r['role']] = (int) $r['cnt'];
        $totalUsers += (int) $r['cnt'];
    }
    
    // Total Vehicles
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM vehicles");
    $stmt->execute();
    $totalVehicles = $stmt->fetchColumn();

    // Total Services
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM service_records");
    $stmt->execute();
    $totalServices = $stmt->fetchColumn();
    
    // Completed Services
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM service_records WHERE status = 'Completed'");
    $stmt->execute();
    $completedServices = $stmt->fetchColumn();
    
    // Upcoming Services (Next 30 days)
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM service_records 
        WHERE next_service_date BETWEEN CURRENT_DATE AND DATE_ADD(CURRENT_DATE, INTERVAL 30 DAY)
    ");
    $stmt->execute();
    $upcomingServices = $stmt->fetchColumn();

    // Overdue Services (next_service_date < CURRENT_DATE and status='Completed' might not make sense, let's use standard logic)
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM service_records 
        WHERE next_service_date < CURRENT_DATE
    ");
    $stmt->execute();
    $overdueServices = $stmt->fetchColumn();
    
    // Total Cost
    $stmt = $pdo->prepare("SELECT SUM(cost) FROM service_records");
    $stmt->execute();
    $totalCost = $stmt->fetchColumn() ?? 0;
    
    // Recent Services
    $stmt = $pdo->prepare("
        SELECT sr.*, v.make, v.model, v.plate_number, u.full_name as owner_name 
        FROM service_records sr
        JOIN vehicles v ON sr.vehicle_id = v.id
        JOIN users u ON v.user_id = u.id
        ORDER BY sr.service_date DESC
        LIMIT 5
    ");
    $stmt->execute();
    $recentServices = $stmt->fetchAll();

    // Recent Users
    $stmt = $pdo->prepare("
        SELECT id, full_name, email, role, created_at FROM users 
        ORDER BY created_at DESC LIMIT 5
    ");
    $stmt->execute();
    $recentUsers = $stmt->fetchAll();

    // System-wide Customer Bookings & Revenue Oversight
    $bStats = $pdo->query("
        SELECT
            SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status IN ('Pending','Confirmed','Checked In','In Progress','Quality Check','Ready for Pickup') THEN 1 ELSE 0 END) AS active
        FROM service_bookings
    ")->fetch();
    $pendingBookings = (int) ($bStats['pending'] ?? 0);
    $activeBookings = (int) ($bStats['active'] ?? 0);

    $customerRevenueCollected = (float) ($pdo->query("
        SELECT COALESCE(SUM(amount_paid), 0) FROM customer_transactions WHERE payment_status <> 'Cancelled'
    ")->fetchColumn() ?? 0);

    $recentBookings = $pdo->query("
        SELECT sb.id, sb.booking_code, sb.service_type, sb.plate_number, sb.status, sb.progress_percent, sb.preferred_date,
               c.full_name AS customer_name, o.full_name AS owner_name
        FROM service_bookings sb
        JOIN users c ON sb.customer_id = c.id
        JOIN users o ON sb.shop_owner_id = o.id
        ORDER BY sb.updated_at DESC, sb.id DESC
        LIMIT 5
    ")->fetchAll();
    
} catch (PDOException $e) {
    error_log("Admin Dashboard Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load dashboard data.";
}
?>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card bg-primary text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Users</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $totalUsers; ?></h2>
                    <div class="small opacity-75 mt-1">
                        <?php echo $roleCounts['user']; ?> Owners · <?php echo $roleCounts['customer']; ?> Customers · <?php echo $roleCounts['admin']; ?> Admins
                    </div>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-people"></i></div>
            </div>
        </div>
    </div>
    
    <div class="col-md-3">
        <div class="card bg-info text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Vehicles</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $totalVehicles; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-car-front"></i></div>
            </div>
        </div>
    </div>
    
    <div class="col-md-3">
        <div class="card bg-success text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Services</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $totalServices; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-tools"></i></div>
            </div>
        </div>
    </div>
    
    <div class="col-md-3">
        <div class="card bg-danger text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Overdue Maintenance</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $overdueServices; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-exclamation-triangle"></i></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card bg-secondary text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Active Bookings</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $activeBookings; ?></h2>
                    <div class="small opacity-75 mt-1"><?php echo $pendingBookings; ?> pending confirmation</div>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-calendar2-check"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card bg-success text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Completed Services</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $completedServices; ?></h2>
                    <div class="small opacity-75 mt-1"><?php echo $upcomingServices; ?> upcoming (30d)</div>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-check-circle"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card bg-warning text-dark h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Maintenance Cost</h6>
                    <h2 class="mb-0 fw-bold">₱<?php echo number_format($totalCost, 2); ?></h2>
                </div>
                <div class="fs-1 opacity-50 fw-bold lh-1" aria-hidden="true">₱</div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card bg-dark text-white h-100 border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Customer Revenue</h6>
                    <h2 class="mb-0 fw-bold">₱<?php echo number_format($customerRevenueCollected, 2); ?></h2>
                    <div class="small opacity-75 mt-1">Collected across shops</div>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-receipt-cutoff"></i></div>
            </div>
        </div>
    </div>
</div>

<!-- Recent Customer Service Bookings Oversight -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 fw-bold text-dark"><i class="bi bi-calendar2-check text-primary me-2"></i>Recent Customer Service Bookings</h6>
        <a href="<?php echo BASE_URL; ?>admin/bookings.php" class="btn btn-sm btn-outline-primary">Manage All Bookings</a>
    </div>
    <div class="card-body p-0">
        <?php if (empty($recentBookings)): ?>
            <div class="p-4 text-center text-muted small">No customer service bookings submitted yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Code</th>
                            <th>Customer</th>
                            <th>Assigned Shop</th>
                            <th>Service / Plate</th>
                            <th>Progress</th>
                            <th class="pe-4">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentBookings as $rb): ?>
                            <tr>
                                <td class="ps-4 fw-semibold text-dark"><?php echo htmlspecialchars($rb['booking_code']); ?></td>
                                <td><?php echo htmlspecialchars($rb['customer_name']); ?></td>
                                <td><?php echo htmlspecialchars($rb['owner_name']); ?></td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($rb['service_type']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($rb['plate_number']); ?> · <?php echo date('M d, Y', strtotime($rb['preferred_date'])); ?></div>
                                </td>
                                <td style="min-width: 120px;">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height: 6px;">
                                            <div class="progress-bar bg-primary" style="width: <?php echo (int) $rb['progress_percent']; ?>%;"></div>
                                        </div>
                                        <small class="text-muted fw-semibold"><?php echo (int) $rb['progress_percent']; ?>%</small>
                                    </div>
                                </td>
                                <td class="pe-4">
                                    <span class="badge <?php echo BookingWorkflow::statusBadgeClass($rb['status']); ?> rounded-pill px-2"><?php echo htmlspecialchars($rb['status']); ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="row">
    <div class="col-lg-8 mb-4">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h6 class="m-0 fw-bold text-dark">Recent System-wide Services</h6>
                <a href="<?php echo BASE_URL; ?>admin/services.php" class="btn btn-sm btn-outline-primary">View All</a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentServices)): ?>
                    <div class="p-4 text-center text-muted">
                        <i class="bi bi-inbox fs-2 mb-2 d-block"></i>
                        No recent services found.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4">Owner</th>
                                    <th>Vehicle</th>
                                    <th>Service Type</th>
                                    <th>Date</th>
                                    <th>Cost</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentServices as $service): ?>
                                    <tr>
                                        <td class="ps-4">
                                            <div class="fw-medium text-dark"><?php echo htmlspecialchars($service['owner_name']); ?></div>
                                        </td>
                                        <td>
                                            <div class="fw-medium text-dark"><?php echo htmlspecialchars($service['make'] . ' ' . $service['model']); ?></div>
                                            <div class="small text-muted"><?php echo htmlspecialchars($service['plate_number']); ?></div>
                                        </td>
                                        <td><?php echo htmlspecialchars($service['service_type']); ?></td>
                                        <td><?php echo date('M d, Y', strtotime($service['service_date'])); ?></td>
                                        <td>₱<?php echo number_format($service['cost'], 2); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <div class="col-lg-4 mb-4">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="m-0 fw-bold text-dark">Recent Users</h6>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentUsers)): ?>
                    <div class="p-4 text-center text-muted">
                        <i class="bi bi-people fs-2 mb-2 d-block"></i>
                        No recent users.
                    </div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($recentUsers as $usr): ?>
                            <li class="list-group-item p-3 border-bottom">
                                <div class="d-flex w-100 justify-content-between align-items-center mb-1">
                                    <a href="<?php echo BASE_URL; ?>admin/user_view.php?id=<?php echo (int) $usr['id']; ?>" class="mb-0 fw-bold text-primary text-decoration-none">
                                        <i class="bi bi-person me-1"></i>
                                        <?php echo htmlspecialchars($usr['full_name']); ?>
                                    </a>
                                    <?php if ($usr['role'] === 'admin'): ?>
                                        <span class="badge bg-primary rounded-pill">Admin</span>
                                    <?php elseif ($usr['role'] === 'customer'): ?>
                                        <span class="badge bg-info text-dark rounded-pill">Customer</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary rounded-pill">Owner</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex justify-content-between align-items-center">
                                    <p class="mb-0 small text-muted"><?php echo htmlspecialchars($usr['email']); ?></p>
                                    <small class="text-muted"><?php echo date('M d', strtotime($usr['created_at'])); ?></small>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="p-3 text-center border-top">
                        <a href="<?php echo BASE_URL; ?>admin/users.php" class="text-decoration-none fw-medium text-primary">View All Users</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
