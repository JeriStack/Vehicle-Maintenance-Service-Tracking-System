<?php
// admin/bookings.php (System-wide Customer Service Bookings Oversight)
$pageTitle = 'All Customer Bookings';
require_once __DIR__ . '/../includes/header.php';
requireAdmin();

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;
use VMS\Services\TransactionCalculator;

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$shopFilter = isset($_GET['shop_id']) && is_numeric($_GET['shop_id']) ? (int) $_GET['shop_id'] : 0;

$stats = ['total' => 0, 'pending' => 0, 'active' => 0, 'completed' => 0];
$bookings = [];
$shopOwners = [];

try {
    $pdo = Database::getInstance();

    $shopOwners = $pdo->query("SELECT id, full_name, email FROM users WHERE role = 'user' AND status = 'active' ORDER BY full_name")->fetchAll();

    $sRow = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status IN ('Confirmed','Checked In','In Progress','Quality Check','Ready for Pickup') THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed
        FROM service_bookings
    ")->fetch();
    if ($sRow) {
        $stats = [
            'total'     => (int) ($sRow['total'] ?? 0),
            'pending'   => (int) ($sRow['pending'] ?? 0),
            'active'    => (int) ($sRow['active'] ?? 0),
            'completed' => (int) ($sRow['completed'] ?? 0),
        ];
    }

    $sql = "
        SELECT sb.*,
               c.full_name AS customer_name, c.email AS customer_email,
               o.full_name AS owner_name,
               ct.reference_no AS invoice_ref, ct.payment_status AS invoice_status, ct.amount AS invoice_amount
        FROM service_bookings sb
        JOIN users c ON sb.customer_id = c.id
        JOIN users o ON sb.shop_owner_id = o.id
        LEFT JOIN customer_transactions ct ON sb.transaction_id = ct.id
        WHERE 1=1
    ";
    $params = [];

    if ($search !== '') {
        $sql .= " AND (sb.booking_code LIKE ? OR c.full_name LIKE ? OR o.full_name LIKE ? OR sb.plate_number LIKE ? OR sb.service_type LIKE ?)";
        $like = '%' . $search . '%';
        $params = array_merge($params, [$like, $like, $like, $like, $like]);
    }
    if ($statusFilter !== '' && in_array($statusFilter, BookingWorkflow::STATUSES, true)) {
        $sql .= " AND sb.status = ?";
        $params[] = $statusFilter;
    }
    if ($shopFilter > 0) {
        $sql .= " AND sb.shop_owner_id = ?";
        $params[] = $shopFilter;
    }

    $sql .= " ORDER BY FIELD(sb.status, 'Pending','Confirmed','Checked In','In Progress','Quality Check','Ready for Pickup','Completed','Cancelled'), sb.preferred_date ASC, sb.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Admin Bookings Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    echo '<div class="alert alert-danger">Failed to load system-wide service bookings.</div>';
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">System-wide Customer Bookings</h1>
        <p class="text-muted small mb-0">Monitor booking pipelines across all shop owners, reassign workload, or resolve stalled appointments.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>admin/users.php?role=customer" class="btn btn-outline-primary shadow-sm">
        <i class="bi bi-people me-1"></i> View Customer Accounts
    </a>
</div>

<!-- KPI Summary -->
<div class="row g-3 mb-4">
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
    <div class="col-md-3">
        <div class="card bg-secondary text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Pending Confirmation</h6>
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
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Active / In Shop</h6>
                    <h2 class="mb-0 fw-bold"><?php echo $stats['active']; ?></h2>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-wrench-adjustable"></i></div>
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
            <div class="col-md-4">
                <label for="q" class="form-label small text-muted mb-1">Search Code, Customer, Shop, Plate, or Service</label>
                <input type="text" class="form-control" id="q" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="BK-..., customer, plate...">
            </div>
            <div class="col-md-3">
                <label for="status" class="form-label small text-muted mb-1">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (BookingWorkflow::STATUSES as $st): ?>
                        <option value="<?php echo $st; ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="shop_id" class="form-label small text-muted mb-1">Shop Owner</label>
                <select class="form-select" id="shop_id" name="shop_id">
                    <option value="">All Shop Owners</option>
                    <?php foreach ($shopOwners as $so): ?>
                        <option value="<?php echo (int) $so['id']; ?>" <?php echo $shopFilter === (int) $so['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($so['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filter</button>
                <a href="<?php echo BASE_URL; ?>admin/bookings.php" class="btn btn-outline-secondary" title="Reset"><i class="bi bi-arrow-counterclockwise"></i></a>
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
                <h5 class="fw-semibold text-dark">No bookings match your filters</h5>
                <p class="mb-0">Customer advance service bookings across the platform will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Code / Schedule</th>
                            <th>Customer</th>
                            <th>Assigned Shop</th>
                            <th>Service &amp; Vehicle</th>
                            <th>Progress</th>
                            <th>Invoice</th>
                            <th class="text-end pe-4">Oversight</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bookings as $b): ?>
                            <?php
                                $badge = BookingWorkflow::statusBadgeClass($b['status']);
                                $isTerminal = in_array($b['status'], ['Completed', 'Cancelled'], true);
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-semibold text-dark"><?php echo htmlspecialchars($b['booking_code']); ?></div>
                                    <div class="small text-muted"><?php echo date('M d, Y', strtotime($b['preferred_date'])); ?> · <?php echo htmlspecialchars(BookingWorkflow::TIME_SLOTS[$b['preferred_time']] ?? $b['preferred_time']); ?></div>
                                </td>
                                <td>
                                    <a href="<?php echo BASE_URL; ?>admin/user_view.php?id=<?php echo (int) $b['customer_id']; ?>" class="fw-medium text-decoration-none">
                                        <?php echo htmlspecialchars($b['customer_name']); ?>
                                    </a>
                                    <div class="small text-muted"><?php echo htmlspecialchars($b['customer_email']); ?></div>
                                </td>
                                <td>
                                    <a href="<?php echo BASE_URL; ?>admin/user_view.php?id=<?php echo (int) $b['shop_owner_id']; ?>" class="fw-medium text-decoration-none">
                                        <?php echo htmlspecialchars($b['owner_name']); ?>
                                    </a>
                                </td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($b['service_type']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($b['vehicle_make'] . ' ' . $b['vehicle_model'] . ' (' . $b['plate_number'] . ')'); ?></div>
                                </td>
                                <td style="min-width: 150px;">
                                    <span class="badge <?php echo $badge; ?> rounded-pill px-2 mb-1"><?php echo htmlspecialchars($b['status']); ?></span>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height: 6px;">
                                            <div class="progress-bar bg-primary" style="width: <?php echo (int) $b['progress_percent']; ?>%;"></div>
                                        </div>
                                        <small class="text-muted fw-semibold"><?php echo (int) $b['progress_percent']; ?>%</small>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($b['invoice_ref'])): ?>
                                        <div class="small fw-semibold text-dark"><?php echo htmlspecialchars($b['invoice_ref']); ?></div>
                                        <span class="badge <?php echo TransactionCalculator::statusBadgeClass($b['invoice_status']); ?> rounded-pill">
                                            <?php echo htmlspecialchars($b['invoice_status']); ?> · ₱<?php echo number_format((float) $b['invoice_amount'], 2); ?>
                                        </span>
                                    <?php elseif ($b['final_cost'] !== null || $b['estimated_cost'] !== null): ?>
                                        <span class="small text-muted">Est. ₱<?php echo number_format((float) ($b['final_cost'] ?? $b['estimated_cost']), 2); ?></span>
                                    <?php else: ?>
                                        <span class="small text-muted">Not billed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-4">
                                    <?php if (!$isTerminal): ?>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button"
                                                    class="btn btn-outline-primary"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#reassignModal"
                                                    data-booking-id="<?php echo (int) $b['id']; ?>"
                                                    data-booking-code="<?php echo htmlspecialchars($b['booking_code']); ?>"
                                                    data-current-owner="<?php echo (int) $b['shop_owner_id']; ?>"
                                                    title="Reassign Shop Owner">
                                                <i class="bi bi-arrow-left-right"></i> Reassign
                                            </button>
                                            <button type="button"
                                                    class="btn btn-outline-danger"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#adminCancelModal"
                                                    data-booking-id="<?php echo (int) $b['id']; ?>"
                                                    data-booking-code="<?php echo htmlspecialchars($b['booking_code']); ?>"
                                                    title="Cancel Booking">
                                                <i class="bi bi-x-circle"></i>
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <span class="small text-muted">Closed</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Reassign Shop Owner Modal -->
<div class="modal fade" id="reassignModal" tabindex="-1" aria-labelledby="reassignModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold" id="reassignModalLabel">Reassign Shop Owner</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST">
                <div class="modal-body p-4">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="admin_reassign_shop">
                    <input type="hidden" name="booking_id" id="reassign_booking_id" value="">

                    <p class="small text-muted mb-3">Reassign booking <strong id="reassign_booking_code"></strong> to another active shop owner. Both the customer and newly assigned shop will be notified.</p>

                    <div class="mb-3">
                        <label for="reassign_shop_owner_id" class="form-label fw-medium">New Shop Owner <span class="text-danger">*</span></label>
                        <select class="form-select" id="reassign_shop_owner_id" name="shop_owner_id" required>
                            <?php foreach ($shopOwners as $so): ?>
                                <option value="<?php echo (int) $so['id']; ?>"><?php echo htmlspecialchars($so['full_name'] . ' (' . $so['email'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label for="reassign_reason" class="form-label fw-medium">Reason <span class="text-muted small">(Optional)</span></label>
                        <input type="text" class="form-control" id="reassign_reason" name="reason" maxlength="255" placeholder="e.g., Balancing bay capacity">
                    </div>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Confirm Reassignment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Admin Force Cancel Modal -->
<div class="modal fade" id="adminCancelModal" tabindex="-1" aria-labelledby="adminCancelModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold text-danger" id="adminCancelModalLabel">Cancel Service Booking</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST">
                <div class="modal-body p-4">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="admin_force_cancel">
                    <input type="hidden" name="booking_id" id="cancel_booking_id" value="">

                    <p>Cancel booking <strong id="cancel_booking_code"></strong>? Both the customer and shop owner will be notified.</p>
                    <div class="mb-0">
                        <label for="admin_cancel_reason" class="form-label fw-medium">Cancellation Reason</label>
                        <input type="text" class="form-control" id="admin_cancel_reason" name="cancel_reason" maxlength="255" required placeholder="e.g., Duplicate booking or customer request">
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

<script>
document.addEventListener('DOMContentLoaded', function () {
    const reassignModal = document.getElementById('reassignModal');
    if (reassignModal) {
        reassignModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            document.getElementById('reassign_booking_id').value = btn.getAttribute('data-booking-id') || '';
            document.getElementById('reassign_booking_code').textContent = btn.getAttribute('data-booking-code') || '';
            const currentOwner = btn.getAttribute('data-current-owner') || '';
            const sel = document.getElementById('reassign_shop_owner_id');
            if (sel && currentOwner) sel.value = currentOwner;
        });
    }

    const cancelModal = document.getElementById('adminCancelModal');
    if (cancelModal) {
        cancelModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            document.getElementById('cancel_booking_id').value = btn.getAttribute('data-booking-id') || '';
            document.getElementById('cancel_booking_code').textContent = btn.getAttribute('data-booking-code') || '';
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
