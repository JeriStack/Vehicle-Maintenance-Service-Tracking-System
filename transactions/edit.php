<?php
// transactions/edit.php
$pageTitle = 'Edit Customer Transaction';
require_once __DIR__ . '/../includes/header.php';
requireUser();

use VMS\Core\Csrf;
use VMS\Services\TransactionCalculator;

$userId = (int) $_SESSION['user_id'];
$txId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : 0;

if ($txId <= 0) {
    $_SESSION['flash_error'] = "Invalid transaction ID.";
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}

try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("SELECT * FROM customer_transactions WHERE id = ? AND user_id = ?");
    $stmt->execute([$txId, $userId]);
    $tx = $stmt->fetch();

    if (!$tx) {
        $_SESSION['flash_error'] = "Transaction not found or permission denied.";
        header("Location: " . BASE_URL . "transactions/index.php");
        exit;
    }

    $vStmt = $pdo->prepare("SELECT id, make, model, plate_number FROM vehicles WHERE user_id = ? ORDER BY make, model");
    $vStmt->execute([$userId]);
    $vehicles = $vStmt->fetchAll();

    $sStmt = $pdo->prepare("
        SELECT sr.id, sr.service_type, sr.service_date, sr.cost, v.plate_number
        FROM service_records sr
        JOIN vehicles v ON sr.vehicle_id = v.id
        WHERE v.user_id = ?
        ORDER BY sr.service_date DESC
        LIMIT 50
    ");
    $sStmt->execute([$userId]);
    $services = $sStmt->fetchAll();

} catch (PDOException $e) {
    error_log("Transaction Edit Load Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load transaction.";
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Edit Transaction</h1>
        <small class="text-muted">Reference: <?php echo htmlspecialchars($tx['reference_no']); ?></small>
    </div>
    <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $tx['id']; ?>" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> Back to Receipt
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST">
            <?php echo Csrf::field(); ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="transaction_id" value="<?php echo (int) $tx['id']; ?>">

            <h5 class="mb-3 text-primary border-bottom pb-2">Customer Details</h5>
            <div class="row mb-4">
                <div class="col-md-6 mb-3">
                    <label for="customer_name" class="form-label fw-medium">Customer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="customer_name" name="customer_name" required maxlength="150" value="<?php echo htmlspecialchars($tx['customer_name']); ?>">
                </div>
                <div class="col-md-6 mb-3">
                    <label for="customer_contact" class="form-label fw-medium">Customer Phone / Email</label>
                    <input type="text" class="form-control" id="customer_contact" name="customer_contact" maxlength="120" value="<?php echo htmlspecialchars($tx['customer_contact'] ?? ''); ?>">
                </div>
            </div>

            <h5 class="mb-3 text-primary border-bottom pb-2">Transaction Details</h5>
            <div class="row mb-3">
                <div class="col-md-4 mb-3">
                    <label for="transaction_type" class="form-label fw-medium">Transaction Type <span class="text-danger">*</span></label>
                    <select class="form-select" id="transaction_type" name="transaction_type" required>
                        <?php foreach (TransactionCalculator::TRANSACTION_TYPES as $type): ?>
                            <option value="<?php echo $type; ?>" <?php echo $tx['transaction_type'] === $type ? 'selected' : ''; ?>><?php echo $type; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="transaction_date" class="form-label fw-medium">Transaction Date <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="transaction_date" name="transaction_date" value="<?php echo htmlspecialchars($tx['transaction_date']); ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="payment_method" class="form-label fw-medium">Payment Method <span class="text-danger">*</span></label>
                    <select class="form-select" id="payment_method" name="payment_method" required>
                        <?php foreach (TransactionCalculator::PAYMENT_METHODS as $method): ?>
                            <option value="<?php echo $method; ?>" <?php echo $tx['payment_method'] === $method ? 'selected' : ''; ?>><?php echo $method; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-6 mb-3">
                    <label for="vehicle_id" class="form-label fw-medium">Linked Vehicle</label>
                    <select class="form-select" id="vehicle_id" name="vehicle_id">
                        <option value="">None / General Transaction</option>
                        <?php foreach ($vehicles as $v): ?>
                            <option value="<?php echo (int) $v['id']; ?>" <?php echo ((int) ($tx['vehicle_id'] ?? 0)) === (int) $v['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($v['make'] . ' ' . $v['model'] . ' (' . $v['plate_number'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label for="service_record_id" class="form-label fw-medium">Linked Service Record</label>
                    <select class="form-select" id="service_record_id" name="service_record_id">
                        <option value="">None</option>
                        <?php foreach ($services as $s): ?>
                            <option value="<?php echo (int) $s['id']; ?>" <?php echo ((int) ($tx['service_record_id'] ?? 0)) === (int) $s['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($s['service_date'] . ' — ' . $s['service_type'] . ' (' . $s['plate_number'] . ') — ₱' . number_format((float) $s['cost'], 2)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-4 mb-3">
                    <label for="amount" class="form-label fw-medium">Total Amount (₱) <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="amount" name="amount" required min="0.01" step="0.01" value="<?php echo htmlspecialchars((string) $tx['amount']); ?>">
                </div>
                <div class="col-md-4 mb-3">
                    <label for="amount_paid" class="form-label fw-medium">Amount Paid (₱)</label>
                    <input type="number" class="form-control" id="amount_paid" name="amount_paid" min="0" step="0.01" value="<?php echo htmlspecialchars((string) $tx['amount_paid']); ?>">
                </div>
                <div class="col-md-4 mb-3">
                    <label for="payment_status" class="form-label fw-medium">Status Override</label>
                    <select class="form-select" id="payment_status" name="payment_status">
                        <option value="Auto" <?php echo $tx['payment_status'] !== 'Cancelled' ? 'selected' : ''; ?>>Auto-calculate from Payment</option>
                        <option value="Cancelled" <?php echo $tx['payment_status'] === 'Cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                    </select>
                </div>
            </div>

            <div class="mb-3">
                <label for="description" class="form-label fw-medium">Description / Items</label>
                <textarea class="form-control" id="description" name="description" rows="3"><?php echo htmlspecialchars($tx['description'] ?? ''); ?></textarea>
            </div>

            <div class="mb-4">
                <label for="notes" class="form-label fw-medium">Internal / Receipt Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="2"><?php echo htmlspecialchars($tx['notes'] ?? ''); ?></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $tx['id']; ?>" class="btn btn-outline-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-save me-1"></i> Save Changes
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
