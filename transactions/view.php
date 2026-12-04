<?php
// transactions/view.php
$pageTitle = 'Transaction Receipt';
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

$payments = [];
try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("
        SELECT ct.*, v.make, v.model, v.year, v.plate_number,
               sr.service_type AS linked_service_type, sr.service_date AS linked_service_date,
               u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
        FROM customer_transactions ct
        JOIN users u ON ct.user_id = u.id
        LEFT JOIN vehicles v ON ct.vehicle_id = v.id
        LEFT JOIN service_records sr ON ct.service_record_id = sr.id
        WHERE ct.id = ? AND ct.user_id = ?
    ");
    $stmt->execute([$txId, $userId]);
    $tx = $stmt->fetch();

    if (!$tx) {
        $_SESSION['flash_error'] = "Transaction not found or permission denied.";
        header("Location: " . BASE_URL . "transactions/index.php");
        exit;
    }

    // Fetch itemized payment history ledger
    $payStmt = $pdo->prepare("
        SELECT id, amount, payment_method, payment_reference, notes, paid_at
        FROM customer_transaction_payments
        WHERE transaction_id = ? AND user_id = ?
        ORDER BY paid_at ASC, id ASC
    ");
    $payStmt->execute([$txId, $userId]);
    $payments = $payStmt->fetchAll();

} catch (PDOException $e) {
    error_log("Transaction View Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load transaction receipt.";
    header("Location: " . BASE_URL . "transactions/index.php");
    exit;
}

$balance = TransactionCalculator::calculateBalance((float) $tx['amount'], (float) $tx['amount_paid'], $tx['payment_status']);
$badgeClass = TransactionCalculator::statusBadgeClass($tx['payment_status']);
?>

<style>
@media print {
    #sidebar-wrapper, nav.navbar, footer, .no-print {
        display: none !important;
    }
    .main-content {
        padding: 0 !important;
    }
    .card {
        box-shadow: none !important;
        border: 1px solid #dee2e6 !important;
    }
}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Transaction Receipt</h1>
        <small class="text-muted"><?php echo htmlspecialchars($tx['reference_no']); ?></small>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-primary" onclick="window.print()">
            <i class="bi bi-printer me-1"></i> Print Receipt
        </button>
        <a href="<?php echo BASE_URL; ?>transactions/edit.php?id=<?php echo (int) $tx['id']; ?>" class="btn btn-outline-secondary">
            <i class="bi bi-pencil me-1"></i> Edit
        </a>
        <a href="<?php echo BASE_URL; ?>transactions/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<div class="row g-4">
    <!-- Receipt Card -->
    <div class="col-lg-8">
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-start border-bottom pb-4 mb-4">
                    <div>
                        <h4 class="fw-bold text-dark mb-1"><?php echo htmlspecialchars($tx['owner_name']); ?></h4>
                        <div class="text-muted small"><?php echo htmlspecialchars($tx['owner_email']); ?></div>
                        <?php if (!empty($tx['owner_phone'])): ?>
                            <div class="text-muted small"><?php echo htmlspecialchars($tx['owner_phone']); ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="text-end">
                        <span class="badge <?php echo $badgeClass; ?> rounded-pill px-3 py-2 mb-2"><?php echo htmlspecialchars($tx['payment_status']); ?></span>
                        <div class="fw-bold text-dark"><?php echo htmlspecialchars($tx['reference_no']); ?></div>
                        <div class="text-muted small">Date: <?php echo date('F d, Y', strtotime($tx['transaction_date'])); ?></div>
                    </div>
                </div>

                <div class="row mb-4">
                    <div class="col-md-6 mb-3 mb-md-0">
                        <div class="text-uppercase small text-muted fw-semibold mb-1">Billed To (Customer)</div>
                        <div class="fw-bold text-dark fs-5"><?php echo htmlspecialchars($tx['customer_name']); ?></div>
                        <?php if (!empty($tx['customer_contact'])): ?>
                            <div class="text-muted small"><?php echo htmlspecialchars($tx['customer_contact']); ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6 text-md-end">
                        <div class="text-uppercase small text-muted fw-semibold mb-1">Transaction Info</div>
                        <div class="fw-medium text-dark"><?php echo htmlspecialchars($tx['transaction_type']); ?></div>
                        <div class="text-muted small">Payment Method: <?php echo htmlspecialchars($tx['payment_method']); ?></div>
                        <?php if (!empty($tx['plate_number'])): ?>
                            <div class="text-muted small">Vehicle: <?php echo htmlspecialchars($tx['make'] . ' ' . $tx['model'] . ' (' . $tx['plate_number'] . ')'); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($tx['linked_service_type'])): ?>
                            <div class="text-muted small">Service: <?php echo htmlspecialchars($tx['linked_service_type'] . ' (' . $tx['linked_service_date'] . ')'); ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Description</th>
                                <th class="text-end" style="width: 180px;">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark"><?php echo htmlspecialchars($tx['transaction_type']); ?></div>
                                    <?php if (!empty($tx['description'])): ?>
                                        <div class="text-muted small mt-1"><?php echo nl2br(htmlspecialchars($tx['description'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-semibold text-dark">₱<?php echo number_format((float) $tx['amount'], 2); ?></td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th class="text-end">Total Amount</th>
                                <th class="text-end">₱<?php echo number_format((float) $tx['amount'], 2); ?></th>
                            </tr>
                            <tr>
                                <th class="text-end text-success">Amount Paid</th>
                                <th class="text-end text-success">₱<?php echo number_format((float) $tx['amount_paid'], 2); ?></th>
                            </tr>
                            <tr>
                                <th class="text-end <?php echo $balance > 0 ? 'text-danger' : 'text-muted'; ?>">Balance Due</th>
                                <th class="text-end fs-5 <?php echo $balance > 0 ? 'text-danger' : 'text-muted'; ?>">₱<?php echo number_format($balance, 2); ?></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <!-- Itemized Payment History Ledger -->
                <?php if (!empty($payments)): ?>
                    <div class="border-top pt-4 mb-3">
                        <div class="text-uppercase small text-muted fw-semibold mb-2">Payment History</div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Date &amp; Time</th>
                                        <th>Method</th>
                                        <th>Reference #</th>
                                        <th>Notes</th>
                                        <th class="text-end">Paid</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($payments as $p): ?>
                                        <tr>
                                            <td class="small"><?php echo date('M d, Y g:i A', strtotime($p['paid_at'])); ?></td>
                                            <td class="small"><?php echo htmlspecialchars($p['payment_method']); ?></td>
                                            <td class="small text-muted"><?php echo htmlspecialchars($p['payment_reference'] ?? '—'); ?></td>
                                            <td class="small text-muted"><?php echo htmlspecialchars($p['notes'] ?? '—'); ?></td>
                                            <td class="text-end fw-semibold text-success">₱<?php echo number_format((float) $p['amount'], 2); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($tx['notes'])): ?>
                    <div class="border-top pt-3">
                        <div class="text-uppercase small text-muted fw-semibold mb-1">Notes</div>
                        <p class="text-muted small mb-0"><?php echo nl2br(htmlspecialchars($tx['notes'])); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Payment & Actions Sidebar -->
    <div class="col-lg-4 no-print">
        <?php if (in_array($tx['payment_status'], ['Pending', 'Partial'], true)): ?>
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-cash-stack me-2 text-success"></i>Record Payment</h6>
                </div>
                <div class="card-body">
                    <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST">
                        <?php echo Csrf::field(); ?>
                        <input type="hidden" name="action" value="record_payment">
                        <input type="hidden" name="transaction_id" value="<?php echo (int) $tx['id']; ?>">

                        <div class="mb-3">
                            <label for="payment_amount" class="form-label fw-medium">Payment Amount (₱)</label>
                            <input type="number" class="form-control" id="payment_amount" name="payment_amount" required min="0.01" max="<?php echo number_format($balance, 2, '.', ''); ?>" step="0.01" value="<?php echo number_format($balance, 2, '.', ''); ?>">
                            <div class="form-text">Remaining balance: ₱<?php echo number_format($balance, 2); ?></div>
                        </div>

                        <div class="mb-3">
                            <label for="payment_method" class="form-label fw-medium">Payment Method</label>
                            <select class="form-select" id="payment_method" name="payment_method">
                                <?php foreach (TransactionCalculator::PAYMENT_METHODS as $method): ?>
                                    <option value="<?php echo $method; ?>" <?php echo $tx['payment_method'] === $method ? 'selected' : ''; ?>><?php echo $method; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="payment_reference" class="form-label fw-medium">Reference # <span class="text-muted small">(Optional)</span></label>
                            <input type="text" class="form-control" id="payment_reference" name="payment_reference" maxlength="100" placeholder="e.g., GCash / Bank Ref #">
                        </div>

                        <div class="mb-3">
                            <label for="payment_notes" class="form-label fw-medium">Payment Note <span class="text-muted small">(Optional)</span></label>
                            <input type="text" class="form-control" id="payment_notes" name="payment_notes" maxlength="255" placeholder="e.g., 2nd installment">
                        </div>

                        <button type="submit" class="btn btn-success w-100">
                            <i class="bi bi-check2-circle me-1"></i> Record Payment
                        </button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-dark">Manage Transaction</h6>
            </div>
            <div class="card-body d-grid gap-2">
                <?php if ($tx['payment_status'] !== 'Cancelled'): ?>
                    <button type="button" class="btn btn-outline-warning w-100" data-bs-toggle="modal" data-bs-target="#cancelTxModal">
                        <i class="bi bi-x-circle me-1"></i> Cancel Transaction
                    </button>
                <?php endif; ?>

                <button type="button" class="btn btn-outline-danger w-100" data-bs-toggle="modal" data-bs-target="#deleteTxModal">
                    <i class="bi bi-trash me-1"></i> Delete Transaction
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Cancel Confirmation Modal -->
<div class="modal fade no-print" id="cancelTxModal" tabindex="-1" aria-labelledby="cancelTxModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold" id="cancelTxModalLabel">Cancel Transaction</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST">
                <div class="modal-body p-4">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="transaction_id" value="<?php echo (int) $tx['id']; ?>">
                    <p class="mb-0">Mark transaction <strong><?php echo htmlspecialchars($tx['reference_no']); ?></strong> for <strong><?php echo htmlspecialchars($tx['customer_name']); ?></strong> as <strong>Cancelled</strong>? This preserves the record while setting its balance due to ₱0.00.</p>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-warning">Confirm Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade no-print" id="deleteTxModal" tabindex="-1" aria-labelledby="deleteTxModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold text-danger" id="deleteTxModalLabel">Delete Transaction</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST">
                <div class="modal-body p-4">
                    <?php echo Csrf::field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="transaction_id" value="<?php echo (int) $tx['id']; ?>">
                    <p class="mb-0">Permanently delete transaction <strong><?php echo htmlspecialchars($tx['reference_no']); ?></strong> and its payment history? This action cannot be undone.</p>
                </div>
                <div class="modal-footer bg-light border-top">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-danger">Delete Permanently</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
