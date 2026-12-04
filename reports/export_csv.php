<?php
// reports/export_csv.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

/**
 * Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) on string cells.
 */
function sanitizeCsvCell(mixed $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

$userId = $_SESSION['user_id'];
$type = $_GET['type'] ?? '';

try {
    $pdo = Database::getInstance();
    
    if ($type === 'maintenance_summary') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=maintenance_summary_' . date('Y-m-d') . '.csv');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Vehicle Make', 'Vehicle Model', 'Plate Number', 'Total Services', 'Completed', 'Total Cost', 'Upcoming', 'Due/Overdue']);
        
        $stmt = $pdo->prepare("
            SELECT 
                v.make, v.model, v.plate_number,
                COUNT(sr.id) as total_services,
                SUM(CASE WHEN sr.status = 'Completed' THEN 1 ELSE 0 END) as completed,
                SUM(sr.cost) as total_cost,
                SUM(CASE WHEN sr.status = 'Completed' AND ((sr.next_service_date IS NOT NULL AND sr.next_service_date > CURRENT_DATE AND sr.next_service_date <= DATE_ADD(CURRENT_DATE, INTERVAL 30 DAY)) OR (sr.next_service_mileage IS NOT NULL AND sr.next_service_mileage > v.current_mileage AND sr.next_service_mileage <= v.current_mileage + 1000)) THEN 1 ELSE 0 END) as upcoming,
                SUM(CASE WHEN sr.status = 'Completed' AND ((sr.next_service_date IS NOT NULL AND sr.next_service_date <= CURRENT_DATE) OR (sr.next_service_mileage IS NOT NULL AND sr.next_service_mileage <= v.current_mileage)) THEN 1 ELSE 0 END) as overdue
            FROM vehicles v
            LEFT JOIN service_records sr ON v.id = sr.vehicle_id
            WHERE v.user_id = ?
            GROUP BY v.id
        ");
        $stmt->execute([$userId]);
        
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                sanitizeCsvCell($row['make']), sanitizeCsvCell($row['model']), sanitizeCsvCell($row['plate_number']),
                $row['total_services'], $row['completed'], $row['total_cost'] ?: '0.00',
                $row['upcoming'], $row['overdue']
            ]);
        }
        fclose($output);
        exit;
        
    } elseif ($type === 'service_history') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=service_history_' . date('Y-m-d') . '.csv');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Date', 'Vehicle', 'Plate Number', 'Service Type', 'Mileage', 'Cost', 'Provider', 'Description', 'Status']);
        
        $vehicleFilter = isset($_GET['vehicle_id']) ? (int)$_GET['vehicle_id'] : '';
        $typeFilter = isset($_GET['service_type']) ? $_GET['service_type'] : '';
        $statusFilter = isset($_GET['status']) ? $_GET['status'] : '';
        $dateFrom = isset($_GET['date_from']) ? $_GET['date_from'] : '';
        $dateTo = isset($_GET['date_to']) ? $_GET['date_to'] : '';

        $query = "SELECT sr.*, v.make, v.model, v.plate_number FROM service_records sr JOIN vehicles v ON sr.vehicle_id = v.id WHERE v.user_id = ?";
        $params = [$userId];
        
        if ($vehicleFilter) { $query .= " AND v.id = ?"; $params[] = $vehicleFilter; }
        if ($typeFilter) { $query .= " AND sr.service_type = ?"; $params[] = $typeFilter; }
        if ($statusFilter) { $query .= " AND sr.status = ?"; $params[] = $statusFilter; }
        if ($dateFrom) { $query .= " AND sr.service_date >= ?"; $params[] = $dateFrom; }
        if ($dateTo) { $query .= " AND sr.service_date <= ?"; $params[] = $dateTo; }
        
        $query .= " ORDER BY sr.service_date DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                sanitizeCsvCell($row['service_date']),
                sanitizeCsvCell($row['make'] . ' ' . $row['model']),
                sanitizeCsvCell($row['plate_number']),
                sanitizeCsvCell($row['service_type']),
                $row['mileage'],
                $row['cost'],
                sanitizeCsvCell($row['service_provider']),
                sanitizeCsvCell($row['description']),
                sanitizeCsvCell($row['status'])
            ]);
        }
        fclose($output);
        exit;

    } elseif ($type === 'customer_transactions') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=customer_transactions_' . date('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Reference No', 'Date', 'Customer', 'Contact', 'Type', 'Vehicle', 'Amount (PHP)', 'Amount Paid (PHP)', 'Balance (PHP)', 'Payment Method', 'Status', 'Description', 'Notes']);

        $search = trim((string) ($_GET['q'] ?? ''));
        $statusFilter = trim((string) ($_GET['status'] ?? ''));
        $typeFilter = trim((string) ($_GET['tx_type'] ?? ''));
        $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
        $dateTo = trim((string) ($_GET['date_to'] ?? ''));

        $query = "
            SELECT ct.*, v.make, v.model, v.plate_number
            FROM customer_transactions ct
            LEFT JOIN vehicles v ON ct.vehicle_id = v.id
            WHERE ct.user_id = ?
        ";
        $params = [$userId];

        if ($search !== '') {
            $query .= " AND (ct.reference_no LIKE ? OR ct.customer_name LIKE ? OR ct.customer_contact LIKE ?)";
            $like = '%' . $search . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($statusFilter !== '') {
            $query .= " AND ct.payment_status = ?";
            $params[] = $statusFilter;
        }
        if ($typeFilter !== '') {
            $query .= " AND ct.transaction_type = ?";
            $params[] = $typeFilter;
        }
        if ($dateFrom !== '') {
            $query .= " AND ct.transaction_date >= ?";
            $params[] = $dateFrom;
        }
        if ($dateTo !== '') {
            $query .= " AND ct.transaction_date <= ?";
            $params[] = $dateTo;
        }

        $query .= " ORDER BY ct.transaction_date DESC, ct.id DESC";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $balance = ($row['payment_status'] === 'Cancelled')
                ? 0.0
                : max(0.0, (float) $row['amount'] - (float) $row['amount_paid']);
            $vehLabel = !empty($row['plate_number'])
                ? trim($row['make'] . ' ' . $row['model'] . ' (' . $row['plate_number'] . ')')
                : 'General';

            fputcsv($output, [
                sanitizeCsvCell($row['reference_no']),
                sanitizeCsvCell($row['transaction_date']),
                sanitizeCsvCell($row['customer_name']),
                sanitizeCsvCell($row['customer_contact'] ?? ''),
                sanitizeCsvCell($row['transaction_type']),
                sanitizeCsvCell($vehLabel),
                number_format((float) $row['amount'], 2, '.', ''),
                number_format((float) $row['amount_paid'], 2, '.', ''),
                number_format($balance, 2, '.', ''),
                sanitizeCsvCell($row['payment_method']),
                sanitizeCsvCell($row['payment_status']),
                sanitizeCsvCell($row['description'] ?? ''),
                sanitizeCsvCell($row['notes'] ?? ''),
            ]);
        }
        fclose($output);
        exit;
    }
    
} catch (PDOException $e) {
    error_log("CSV Export Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    die("An error occurred generating the CSV.");
}

header("Location: " . BASE_URL . "reports/index.php");
exit;
