<?php
// customer/book.php
$pageTitle = 'Book a Service';
require_once __DIR__ . '/../includes/header.php';
requireCustomer();

use VMS\Core\Csrf;
use VMS\Services\BookingWorkflow;

$customerId = (int) $_SESSION['user_id'];
$rebookId = isset($_GET['rebook']) && is_numeric($_GET['rebook']) ? (int) $_GET['rebook'] : 0;

$shops = [];
$serviceTypes = [];
$previousVehicles = [];
$prefill = [
    'shop_owner_id'       => 0,
    'maintenance_type_id' => 0,
    'service_type'        => '',
    'vehicle_make'        => '',
    'vehicle_model'       => '',
    'vehicle_year'        => '',
    'plate_number'        => '',
];

try {
    $pdo = Database::getInstance();

    // Active Shop / Vehicle Owners available to receive bookings
    $shops = $pdo->query("SELECT id, full_name, email, phone FROM users WHERE role = 'user' AND status = 'active' ORDER BY full_name")->fetchAll();
    $serviceTypes = $pdo->query("SELECT id, name, description, default_interval_days FROM maintenance_types WHERE is_active = 1 ORDER BY id")->fetchAll();

    // Previously booked vehicles for one-click reuse
    $pvStmt = $pdo->prepare("
        SELECT vehicle_make, vehicle_model, vehicle_year, plate_number
        FROM service_bookings
        WHERE customer_id = ?
        GROUP BY plate_number, vehicle_make, vehicle_model, vehicle_year
        ORDER BY MAX(id) DESC
        LIMIT 6
    ");
    $pvStmt->execute([$customerId]);
    $previousVehicles = $pvStmt->fetchAll();

    // Optional rebook prefill (strictly scoped to current customer)
    if ($rebookId > 0) {
        $rbStmt = $pdo->prepare("
            SELECT shop_owner_id, maintenance_type_id, service_type, vehicle_make, vehicle_model, vehicle_year, plate_number
            FROM service_bookings
            WHERE id = ? AND customer_id = ?
            LIMIT 1
        ");
        $rbStmt->execute([$rebookId, $customerId]);
        $rb = $rbStmt->fetch();
        if ($rb) {
            $prefill = [
                'shop_owner_id'       => (int) $rb['shop_owner_id'],
                'maintenance_type_id' => (int) ($rb['maintenance_type_id'] ?? 0),
                'service_type'        => (string) $rb['service_type'],
                'vehicle_make'        => (string) $rb['vehicle_make'],
                'vehicle_model'       => (string) $rb['vehicle_model'],
                'vehicle_year'        => $rb['vehicle_year'] !== null ? (string) $rb['vehicle_year'] : '',
                'plate_number'        => (string) $rb['plate_number'],
            ];
        }
    }
} catch (PDOException $e) {
    error_log("Customer Book Load Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Book a Service in Advance</h1>
        <p class="text-muted small mb-0">Reserve a service slot with a shop owner and get a live tracking code immediately.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>customer/bookings.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> My Bookings
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <?php if (empty($shops)): ?>
            <div class="alert alert-warning mb-0">No active shop owners are currently available to accept bookings.</div>
        <?php else: ?>
            <form action="<?php echo BASE_URL; ?>actions/booking_action.php" method="POST">
                <?php echo Csrf::field(); ?>
                <input type="hidden" name="action" value="create_booking">

                <h5 class="mb-3 text-primary border-bottom pb-2">1. Select Shop &amp; Service</h5>
                <div class="row mb-4">
                    <div class="col-md-6 mb-3">
                        <label for="shop_owner_id" class="form-label fw-medium">Service Shop / Owner <span class="text-danger">*</span></label>
                        <select class="form-select" id="shop_owner_id" name="shop_owner_id" required>
                            <?php foreach ($shops as $shop): ?>
                                <option value="<?php echo (int) $shop['id']; ?>" <?php echo $prefill['shop_owner_id'] === (int) $shop['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($shop['full_name'] . (!empty($shop['phone']) ? ' (' . $shop['phone'] . ')' : '')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label for="maintenance_type_id" class="form-label fw-medium">Service Package <span class="text-danger">*</span></label>
                        <select class="form-select" id="maintenance_type_id" name="maintenance_type_id">
                            <option value="">-- Choose from catalog or specify custom below --</option>
                            <?php foreach ($serviceTypes as $st): ?>
                                <option value="<?php echo (int) $st['id']; ?>" data-name="<?php echo htmlspecialchars($st['name']); ?>" <?php echo $prefill['maintenance_type_id'] === (int) $st['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($st['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-12">
                        <label for="service_type" class="form-label fw-medium">Service Requested <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="service_type" name="service_type" required maxlength="120" value="<?php echo htmlspecialchars($prefill['service_type']); ?>" placeholder="e.g., Oil & Filter Change, Brake Inspection, Full Tune-up">
                    </div>
                </div>

                <h5 class="mb-3 text-primary border-bottom pb-2">2. Your Vehicle Information</h5>
                <?php if (!empty($previousVehicles)): ?>
                    <div class="mb-3">
                        <div class="small text-muted mb-2"><i class="bi bi-lightning-charge text-warning me-1"></i>Quick-fill from your previous vehicles:</div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($previousVehicles as $pv): ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary rounded-pill reuse-vehicle-btn"
                                        data-make="<?php echo htmlspecialchars($pv['vehicle_make']); ?>"
                                        data-model="<?php echo htmlspecialchars($pv['vehicle_model']); ?>"
                                        data-year="<?php echo htmlspecialchars((string) ($pv['vehicle_year'] ?? '')); ?>"
                                        data-plate="<?php echo htmlspecialchars($pv['plate_number']); ?>">
                                    <i class="bi bi-car-front me-1"></i>
                                    <?php echo htmlspecialchars(trim(($pv['vehicle_year'] ?? '') . ' ' . $pv['vehicle_make'] . ' ' . $pv['vehicle_model']) . ' (' . $pv['plate_number'] . ')'); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="row mb-4">
                    <div class="col-md-3 mb-3">
                        <label for="vehicle_make" class="form-label fw-medium">Make <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vehicle_make" name="vehicle_make" required value="<?php echo htmlspecialchars($prefill['vehicle_make']); ?>" placeholder="e.g., Toyota">
                    </div>
                    <div class="col-md-3 mb-3">
                        <label for="vehicle_model" class="form-label fw-medium">Model <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vehicle_model" name="vehicle_model" required value="<?php echo htmlspecialchars($prefill['vehicle_model']); ?>" placeholder="e.g., Vios">
                    </div>
                    <div class="col-md-3 mb-3">
                        <label for="vehicle_year" class="form-label fw-medium">Year</label>
                        <input type="number" class="form-control" id="vehicle_year" name="vehicle_year" min="1950" max="<?php echo date('Y') + 2; ?>" value="<?php echo htmlspecialchars($prefill['vehicle_year']); ?>" placeholder="e.g., 2022">
                    </div>
                    <div class="col-md-3 mb-3">
                        <label for="plate_number" class="form-label fw-medium">Plate Number <span class="text-danger">*</span></label>
                        <input type="text" class="form-control text-uppercase" id="plate_number" name="plate_number" required value="<?php echo htmlspecialchars($prefill['plate_number']); ?>" placeholder="e.g., ABC-1234">
                    </div>
                </div>

                <h5 class="mb-3 text-primary border-bottom pb-2">3. Preferred Schedule &amp; Notes</h5>
                <div class="row mb-3">
                    <div class="col-md-6 mb-3">
                        <label for="preferred_date" class="form-label fw-medium">Preferred Date <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="preferred_date" name="preferred_date" required min="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d', strtotime('+1 day')); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label for="preferred_time" class="form-label fw-medium">Preferred Time Slot <span class="text-danger">*</span></label>
                        <select class="form-select" id="preferred_time" name="preferred_time" required>
                            <?php foreach (BookingWorkflow::TIME_SLOTS as $val => $label): ?>
                                <option value="<?php echo $val; ?>" <?php echo $val === '09:00' ? 'selected' : ''; ?>><?php echo $label; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="customer_notes" class="form-label fw-medium">Issue Description / Special Requests</label>
                    <textarea class="form-control" id="customer_notes" name="customer_notes" rows="3" placeholder="Describe any noises, warning lights, preferred parts, or drop-off instructions..."></textarea>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <a href="<?php echo BASE_URL; ?>customer/dashboard.php" class="btn btn-outline-secondary">Cancel</a>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-calendar-check me-1"></i> Submit Advance Booking
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const mtSelect = document.getElementById('maintenance_type_id');
    const serviceInput = document.getElementById('service_type');
    if (mtSelect && serviceInput) {
        mtSelect.addEventListener('change', function () {
            const opt = mtSelect.options[mtSelect.selectedIndex];
            const name = opt ? opt.getAttribute('data-name') : '';
            if (name) {
                serviceInput.value = name;
            }
        });
    }

    document.querySelectorAll('.reuse-vehicle-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('vehicle_make').value = btn.getAttribute('data-make') || '';
            document.getElementById('vehicle_model').value = btn.getAttribute('data-model') || '';
            document.getElementById('vehicle_year').value = btn.getAttribute('data-year') || '';
            document.getElementById('plate_number').value = btn.getAttribute('data-plate') || '';
        });
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
