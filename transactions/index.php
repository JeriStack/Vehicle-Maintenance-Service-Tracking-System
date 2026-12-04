<?php
// transactions/index.php
$pageTitle = 'Customer Transactions';
require_once __DIR__ . '/../includes/header.php';
requireUser();

use VMS\Core\Csrf;
use VMS\Services\TransactionCalculator;

$userId = (int) $_SESSION['user_id'];
$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$typeFilter = trim((string) ($_GET['type'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 15;

$transactions = [];
$totalFiltered = 0;
$totalPages = 1;
$summary = [
    'total_count'      => 0,
    'total_billed'     => 0.0,
    'total_collected'  => 0.0,
    'total_balance'    => 0.0,
];

try {
    $pdo = Database::getInstance();

    // Summary KPIs across owner transactions
    $sumStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_count,
            COALESCE(SUM(CASE WHEN payment_status != 'Cancelled' THEN amount ELSE 0 END), 0) AS total_billed,
            COALESCE(SUM(CASE WHEN payment_status != 'Cancelled' THEN amount_paid ELSE 0 END), 0) AS total_collected,
            COALESCE(SUM(CASE WHEN payment_status != 'Cancelled' THEN GREATEST(amount - amount_paid, 0) ELSE 0 END), 0) AS total_balance
        FROM customer_transactions
        WHERE user_id = ?
    ");
    $sumStmt->execute([$userId]);
    $sumRow = $sumStmt->fetch();
    if ($sumRow) {
        $summary = [
            'total_count'     => (int) $sumRow['total_count'],
            'total_billed'    => (float) $sumRow['total_billed'],
            'total_collected' => (float) $sumRow['total_collected'],
            'total_balance'   => (float) $sumRow['total_balance'],
        ];
    }

    // Build filtered WHERE clause
    $where = " WHERE ct.user_id = ?";
    $params = [$userId];

    if ($search !== '') {
        $where .= " AND (ct.reference_no LIKE ? OR ct.customer_name LIKE ? OR ct.customer_contact LIKE ?)";
        $like = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    if ($statusFilter !== '' && in_array($statusFilter, TransactionCalculator::PAYMENT_STATUSES, true)) {
        $where .= " AND ct.payment_status = ?";
        $params[] = $statusFilter;
    }

    if ($typeFilter !== '' && in_array($typeFilter, TransactionCalculator::TRANSACTION_TYPES, true)) {
        $where .= " AND ct.transaction_type = ?";
        $params[] = $typeFilter;
    }

    if ($dateFrom !== '' && TransactionCalculator::isValidCalendarDate($dateFrom)) {
        $where .= " AND ct.transaction_date >= ?";
        $params[] = $dateFrom;
    }

    if ($dateTo !== '' && TransactionCalculator::isValidCalendarDate($dateTo)) {
        $where .= " AND ct.transaction_date <= ?";
        $params[] = $dateTo;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM customer_transactions ct" . $where);
    $countStmt->execute($params);
    $totalFiltered = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT ct.*, v.make, v.model, v.plate_number
        FROM customer_transactions ct
        LEFT JOIN vehicles v ON ct.vehicle_id = v.id
        {$where}
        ORDER BY ct.transaction_date DESC, ct.id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $transactions = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Transactions Index Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    echo '<div class="alert alert-danger">Failed to load customer transactions.</div>';
}

$exportQuery = http_build_query(array_filter([
    'type'      => 'customer_transactions',
    'q'         => $search,
    'status'    => $statusFilter,
    'tx_type'   => $typeFilter,
    'date_from' => $dateFrom,
    'date_to'   => $dateTo,
], static fn($v) => $v !== ''));
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-0 fw-bold text-dark">Customer Transactions</h1>
        <p class="text-muted small mb-0">Bill customers, track installment payments, export ledgers, and issue receipts.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?php echo BASE_URL; ?>reports/export_csv.php?<?php echo htmlspecialchars($exportQuery); ?>" class="btn btn-outline-success shadow-sm">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export CSV
        </a>
        <a href="<?php echo BASE_URL; ?>transactions/create.php" class="btn btn-primary shadow-sm">
            <i class="bi bi-plus-lg me-1"></i> New Transaction
        </a>
    </div>
</div>

<!-- KPI Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card bg-primary text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Billed</h6>
                    <h3 class="mb-0 fw-bold">₱<?php echo number_format($summary['total_billed'], 2); ?></h3>
                </div>
                <div class="fs-1 opacity-50 fw-bold lh-1" aria-hidden="true">₱</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Total Collected</h6>
                    <h3 class="mb-0 fw-bold">₱<?php echo number_format($summary['total_collected'], 2); ?></h3>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-cash-coin"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-warning text-dark h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Outstanding Balance</h6>
                    <h3 class="mb-0 fw-bold">₱<?php echo number_format($summary['total_balance'], 2); ?></h3>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-hourglass-split"></i></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-info text-white h-100 border-0 shadow-sm metric-card">
            <div class="card-body d-flex align-items-center justify-content-between">
                <div>
                    <h6 class="text-uppercase fw-semibold mb-1 opacity-75">Transactions</h6>
                    <h3 class="mb-0 fw-bold"><?php echo $summary['total_count']; ?></h3>
                </div>
                <div class="fs-1 opacity-50"><i class="bi bi-receipt-cutoff"></i></div>
            </div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3">
        <form action="<?php echo BASE_URL; ?>transactions/index.php" method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="q" class="form-label small text-muted mb-1">Search Reference / Customer</label>
                <input type="text" class="form-control" id="q" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="TXN-..., name, or contact">
            </div>
            <div class="col-md-2">
                <label for="status" class="form-label small text-muted mb-1">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (TransactionCalculator::PAYMENT_STATUSES as $st): ?>
                        <option value="<?php echo $st; ?>" <?php echo $statusFilter === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="type" class="form-label small text-muted mb-1">Type</label>
                <select class="form-select" id="type" name="type">
                    <option value="">All Types</option>
                    <?php foreach (TransactionCalculator::TRANSACTION_TYPES as $tp): ?>
                        <option value="<?php echo $tp; ?>" <?php echo $typeFilter === $tp ? 'selected' : ''; ?>><?php echo $tp; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="date_from" class="form-label small text-muted mb-1">From Date</label>
                <input type="date" class="form-control" id="date_from" name="date_from" value="<?php echo htmlspecialchars($dateFrom); ?>">
            </div>
            <div class="col-md-2">
                <label for="date_to" class="form-label small text-muted mb-1">To Date</label>
                <input type="date" class="form-control" id="date_to" name="date_to" value="<?php echo htmlspecialchars($dateTo); ?>">
            </div>
            <div class="col-md-1 d-flex gap-1">
                <button type="submit" class="btn btn-primary w-100" title="Apply filters"><i class="bi bi-funnel"></i></button>
                <a href="<?php echo BASE_URL; ?>transactions/index.php" class="btn btn-outline-secondary" title="Reset filters"><i class="bi bi-arrow-counterclockwise"></i></a>
            </div>
        </form>
    </div>
</div>

<!-- Transactions Table -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($transactions)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-receipt-cutoff fs-1 d-block mb-3 opacity-50"></i>
                <h5 class="fw-semibold text-dark">No matching customer transactions</h5>
                <p class="mb-3">Record customer billings, vehicle rentals, or parts sales to track payments and issue printable receipts.</p>
                <a href="<?php echo BASE_URL; ?>transactions/create.php" class="btn btn-primary">
                    <i class="bi bi-plus-lg me-1"></i> Create Transaction
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Reference / Date</th>
                            <th>Customer</th>
                            <th>Type &amp; Vehicle</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">Paid</th>
                            <th class="text-end">Balance</th>
                            <th>Method</th>
                            <th>Status</th>
                            <th class="text-end pe-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $tx): ?>
                            <?php
                                $balance = TransactionCalculator::calculateBalance((float) $tx['amount'], (float) $tx['amount_paid'], $tx['payment_status']);
                                $badgeClass = TransactionCalculator::statusBadgeClass($tx['payment_status']);
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-semibold text-dark"><?php echo htmlspecialchars($tx['reference_no']); ?></div>
                                    <div class="small text-muted"><?php echo date('M d, Y', strtotime($tx['transaction_date'])); ?></div>
                                </td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($tx['customer_name']); ?></div>
                                    <?php if (!empty($tx['customer_contact'])): ?>
                                        <div class="small text-muted"><?php echo htmlspecialchars($tx['customer_contact']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="fw-medium text-dark"><?php echo htmlspecialchars($tx['transaction_type']); ?></div>
                                    <?php if (!empty($tx['plate_number'])): ?>
                                        <div class="small text-muted"><?php echo htmlspecialchars($tx['make'] . ' ' . $tx['model'] . ' (' . $tx['plate_number'] . ')'); ?></div>
                                    <?php else: ?>
                                        <div class="small text-muted">General</div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-semibold text-dark">₱<?php echo number_format((float) $tx['amount'], 2); ?></td>
                                <td class="text-end text-success">₱<?php echo number_format((float) $tx['amount_paid'], 2); ?></td>
                                <td class="text-end <?php echo $balance > 0 ? 'text-danger fw-semibold' : 'text-muted'; ?>">₱<?php echo number_format($balance, 2); ?></td>
                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($tx['payment_method']); ?></span></td>
                                <td><span class="badge <?php echo $badgeClass; ?> rounded-pill px-3"><?php echo htmlspecialchars($tx['payment_status']); ?></span></td>
                                <td class="text-end pe-4 text-nowrap">
                                    <a href="<?php echo BASE_URL; ?>transactions/view.php?id=<?php echo (int) $tx['id']; ?>" class="btn btn-sm btn-outline-primary" title="View Receipt">
                                        <i class="bi bi-receipt"></i>
                                    </a>
                                    <a href="<?php echo BASE_URL; ?>transactions/edit.php?id=<?php echo (int) $tx['id']; ?>" class="btn btn-sm btn-outline-secondary" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php if (in_array($tx['payment_status'], ['Pending', 'Partial'], true)): ?>
                                        <form action="<?php echo BASE_URL; ?>actions/transaction_action.php" method="POST" class="d-inline">
                                            <?php echo Csrf::field(); ?>
                                            <input type="hidden" name="action" value="record_payment">
                                            <input type="hidden" name="transaction_id" value="<?php echo (int) $tx['id']; ?>">
                                            <input type="hidden" name="payment_method" value="<?php echo htmlspecialchars($tx['payment_method']); ?>">
                                            <input type="hidden" name="mark_full_paid" value="1">
                                            <button type="submit" class="btn btn-sm btn-outline-success" title="Mark as Fully Paid">
                                                <i class="bi bi-check2-circle"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="card-footer bg-white border-top d-flex justify-content-between align-items-center py-3 px-4">
                    <small class="text-muted">Showing page <?php echo $page; ?> of <?php echo $totalPages; ?> (<?php echo $totalFiltered; ?> total)</small>
                    <nav aria-label="Transactions pagination">
                        <ul class="pagination pagination-sm mb-0">
                            <?php
                                $baseParams = array_filter([
                                    'q'         => $search,
                                    'status'    => $statusFilter,
                                    'type'      => $typeFilter,
                                    'date_from' => $dateFrom,
                                    'date_to'   => $dateTo,
                                ], static fn($v) => $v !== '');
                            ?>
                            <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?<?php echo htmlspecialchars(http_build_query(array_merge($baseParams, ['page' => max(1, $page - 1)]))); ?>">Previous</a>
                            </li>
                            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                                <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?<?php echo htmlspecialchars(http_build_query(array_merge($baseParams, ['page' => $p]))); ?>"><?php echo $p; ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?<?php echo htmlspecialchars(http_build_query(array_merge($baseParams, ['page' => min($totalPages, $page + 1)]))); ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
