<?php
// transactions/create.php
$pageTitle = 'New Customer Transaction';
require_once __DIR__ . '/../includes/header.php';
requireUser();

use VMS\Core\Csrf;
use VMS\Services\TransactionCalculator;

$userId = (int) $_SESSION['user_id'];
$preselectVehicle = isset($_GET['vehicle_id']) && is_numeric($_GET['vehicle_id']) ? (int) $_GET['vehicle_id'] : 0;
$preselectService = isset($_GET['service_id']) && is_numeric($_GET['service_id']) ? (int) $_GET['service_id'] : 0;

$prefillAmount = '';
$prefillDescription = '';

$vehicles = [];
$services = [];
try {
    $pdo = Database::getInstance();

    $vStmt = $pdo->prepare("SELECT id, make, model, plate_number FROM vehicles WHERE user_id = ? ORDER BY make, model");
    $vStmt->execute([$userId]);
    $vehicles = $vStmt->fetchAll();

    $sStmt = $pdo->prepare("
        SELECT sr.id, sr.vehicle_id, sr.service_type, sr.service_date, sr.cost, sr.description, v.plate_number
        FROM service_records sr
        JOIN vehicles v ON sr.vehicle_id = v.id
        WHERE v.user_id = ?
        ORDER BY sr.service_date DESC
        LIMIT 50
    ");
    $sStmt->execute([$userId]);
    $services = $sStmt->fetchAll();

    // Server-side auto-prefill when launched directly from a service record
    if ($preselectService > 0) {
        foreach ($services as $s) {
            if ((int) $s['id'] === $preselectService) {
                if ($preselectVehicle <= 0) {
                    $preselectVehicle = (int) $s['vehicle_id'];
                }
                $prefillAmount = number_format((float) $s['cost'], 2, '.', '');
                $prefillDescription = trim($s['service_type'] . (!empty($s['description']) ? ' — ' . $s['description'] : ''));
                break;
            }
        }
    }
} catch (PDOException $e) {
    error_log("Transaction Create Load Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0 fw-bold text-dark">New Customer Transaction</h1>
    <a href="<?php echo BASE_URL; ?>transactions/index.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> Back to Transactions
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST">
            <?php echo Csrf::field(); ?>
            <input type="hidden" name="action" value="create">

            <h5 class="mb-3 text-primary border-bottom pb-2">Customer Details</h5>
            <div class="row mb-4">
                <div class="col-md-6 mb-3">
                    <label for="customer_name" class="form-label fw-medium">Customer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="customer_name" name="customer_name" required maxlength="150" placeholder="e.g., Juan Dela Cruz" autofocus>
                </div>
                <div class="col-md-6 mb-3">
                    <label for="customer_contact" class="form-label fw-medium">Customer Phone / Email</label>
                    <input type="text" class="form-control" id="customer_contact" name="customer_contact" maxlength="120" placeholder="e.g., 0917-123-4567 or customer@email.com">
                </div>
            </div>

            <h5 class="mb-3 text-primary border-bottom pb-2">Transaction Details</h5>
            <div class="row mb-3">
                <div class="col-md-4 mb-3">
                    <label for="transaction_type" class="form-label fw-medium">Transaction Type <span class="text-danger">*</span></label>
                    <select class="form-select" id="transaction_type" name="transaction_type" required>
                        <?php foreach (TransactionCalculator::TRANSACTION_TYPES as $type): ?>
                            <option value="<?php echo $type; ?>"><?php echo $type; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="transaction_date" class="form-label fw-medium">Transaction Date <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="transaction_date" name="transaction_date" value="<?php echo date('Y-m-d'); ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="payment_method" class="form-label fw-medium">Payment Method <span class="text-danger">*</span></label>
                    <select class="form-select" id="payment_method" name="payment_method" required>
                        <?php foreach (TransactionCalculator::PAYMENT_METHODS as $method): ?>
                            <option value="<?php echo $method; ?>"><?php echo $method; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-6 mb-3">
                    <label for="vehicle_id" class="form-label fw-medium">Linked Vehicle <span class="text-muted small">(Optional)</span></label>
                    <select class="form-select" id="vehicle_id" name="vehicle_id">
                        <option value="">None / General Transaction</option>
                        <?php foreach ($vehicles as $v): ?>
                            <option value="<?php echo (int) $v['id']; ?>" <?php echo $preselectVehicle === (int) $v['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($v['make'] . ' ' . $v['model'] . ' (' . $v['plate_number'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label for="service_record_id" class="form-label fw-medium">Linked Service Record <span class="text-muted small">(Optional)</span></label>
                    <select class="form-select" id="service_record_id" name="service_record_id">
                        <option value="">None</option>
                        <?php foreach ($services as $s): ?>
                            <option value="<?php echo (int) $s['id']; ?>"
                                    data-cost="<?php echo htmlspecialchars((string) $s['cost']); ?>"
                                    data-vehicle="<?php echo (int) $s['vehicle_id']; ?>"
                                    data-desc="<?php echo htmlspecialchars(trim($s['service_type'] . (!empty($s['description']) ? ' — ' . $s['description'] : ''))); ?>"
                                    <?php echo $preselectService === (int) $s['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($s['service_date'] . ' — ' . $s['service_type'] . ' (' . $s['plate_number'] . ') — ₱' . number_format((float) $s['cost'], 2)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-4 mb-3">
                    <label for="amount" class="form-label fw-medium">Total Amount (₱) <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="amount" name="amount" required min="0.01" step="0.01" value="<?php echo htmlspecialchars($prefillAmount); ?>" placeholder="0.00">
                </div>
                <div class="col-md-4 mb-3">
                    <label for="amount_paid" class="form-label fw-medium">Amount Paid Now (₱)</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="amount_paid" name="amount_paid" min="0" step="0.01" value="0.00">
                        <button type="button" class="btn btn-outline-success" id="payFullBtn" title="Set Amount Paid equal to Total Amount">Full</button>
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="payment_reference" class="form-label fw-medium">Payment Ref # <span class="text-muted small">(Optional)</span></label>
                    <input type="text" class="form-control" id="payment_reference" name="payment_reference" maxlength="100" placeholder="e.g., GCash / Bank Ref #">
                </div>
            </div>

            <!-- Live Payment Preview -->
            <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center py-2 px-3 mb-4" id="paymentPreviewBar">
                <div class="small">
                    <span class="text-muted">Computed Balance Due:</span>
                    <strong class="ms-1 text-dark" id="liveBalanceText">₱0.00</strong>
                </div>
                <div>
                    <span class="badge bg-secondary rounded-pill px-3" id="liveStatusBadge">Pending</span>
                </div>
            </div>

            <div class="mb-3">
                <label for="description" class="form-label fw-medium">Description / Items</label>
                <textarea class="form-control" id="description" name="description" rows="3" placeholder="Details of service, rental period, or items sold..."><?php echo htmlspecialchars($prefillDescription); ?></textarea>
            </div>

            <div class="mb-4">
                <label for="notes" class="form-label fw-medium">Internal / Receipt Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="2" placeholder="Remarks, warranty info, or payment terms..."></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <a href="<?php echo BASE_URL; ?>transactions/index.php" class="btn btn-outline-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i> Save Transaction
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const serviceSelect = document.getElementById('service_record_id');
    const vehicleSelect = document.getElementById('vehicle_id');
    const amountInput = document.getElementById('amount');
    const paidInput = document.getElementById('amount_paid');
    const descInput = document.getElementById('description');
    const payFullBtn = document.getElementById('payFullBtn');
    const balanceText = document.getElementById('liveBalanceText');
    const statusBadge = document.getElementById('liveStatusBadge');

    const refreshPreview = () => {
        const amt = Math.max(0, parseFloat(amountInput?.value || '0') || 0);
        const paid = Math.max(0, parseFloat(paidInput?.value || '0') || 0);
        const bal = Math.max(0, amt - paid);

        if (balanceText) {
            balanceText.textContent = '₱' + bal.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        if (statusBadge) {
            statusBadge.className = 'badge rounded-pill px-3 ';
            if (amt > 0 && paid >= amt) {
                statusBadge.className += 'bg-success';
                statusBadge.textContent = 'Paid';
            } else if (paid > 0 && paid < amt) {
                statusBadge.className += 'bg-warning text-dark';
                statusBadge.textContent = 'Partial';
            } else {
                statusBadge.className += 'bg-secondary';
                statusBadge.textContent = 'Pending';
            }
        }
    };

    if (payFullBtn && amountInput && paidInput) {
        payFullBtn.addEventListener('click', function () {
            const amt = parseFloat(amountInput.value || '0');
            if (amt > 0) {
                paidInput.value = amt.toFixed(2);
                refreshPreview();
            }
        });
    }

    if (amountInput) amountInput.addEventListener('input', refreshPreview);
    if (paidInput) paidInput.addEventListener('input', refreshPreview);

    if (serviceSelect) {
        serviceSelect.addEventListener('change', function () {
            const opt = serviceSelect.options[serviceSelect.selectedIndex];
            if (opt && opt.value) {
                const vId = opt.getAttribute('data-vehicle');
                const cost = opt.getAttribute('data-cost');
                const desc = opt.getAttribute('data-desc');
                if (vId && vehicleSelect) vehicleSelect.value = vId;
                if (cost && amountInput && (!amountInput.value || parseFloat(amountInput.value) === 0)) {
                    amountInput.value = parseFloat(cost).toFixed(2);
                }
                if (desc && descInput && !descInput.value.trim()) {
                    descInput.value = desc;
                }
                refreshPreview();
            }
        });
    }

    refreshPreview();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
