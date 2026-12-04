<?php
// includes/sidebar.php
$sidebarRole = (string) ($_SESSION['role'] ?? 'user');
$sidebarPendingBookings = 0;
$sidebarActiveCustomerBookings = 0;

if (isset($_SESSION['user_id'])) {
    try {
        $sbPdo = Database::getInstance();
        if ($sidebarRole === 'user') {
            $sbStmt = $sbPdo->prepare("SELECT COUNT(*) FROM service_bookings WHERE shop_owner_id = ? AND status = 'Pending'");
            $sbStmt->execute([(int) $_SESSION['user_id']]);
            $sidebarPendingBookings = (int) $sbStmt->fetchColumn();
        } elseif ($sidebarRole === 'admin') {
            $sidebarPendingBookings = (int) $sbPdo->query("SELECT COUNT(*) FROM service_bookings WHERE status = 'Pending'")->fetchColumn();
        } elseif ($sidebarRole === 'customer') {
            $sbStmt = $sbPdo->prepare("SELECT COUNT(*) FROM service_bookings WHERE customer_id = ? AND status NOT IN ('Completed', 'Cancelled')");
            $sbStmt->execute([(int) $_SESSION['user_id']]);
            $sidebarActiveCustomerBookings = (int) $sbStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $sidebarPendingBookings = 0;
        $sidebarActiveCustomerBookings = 0;
    }
}

$reqUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
$homeUrl = dashboardUrlForRole($sidebarRole);
$roleLabel = $sidebarRole === 'admin' ? 'Administrator' : ($sidebarRole === 'customer' ? 'Customer Portal' : 'Shop / Owner');
$roleIcon  = $sidebarRole === 'admin' ? 'bi-shield-check' : ($sidebarRole === 'customer' ? 'bi-person-badge' : 'bi-shop');

$isSettingsActive = (str_contains($reqUri, 'settings/index') || str_contains($reqUri, 'auth/change_password'));
?>
<!-- Mobile Off-Canvas Backdrop -->
<div id="sidebarBackdrop" class="vms-sidebar-backdrop" aria-hidden="true"></div>

<!-- Sidebar -->
<aside class="sidebar border-end bg-dark text-white" id="sidebar-wrapper" aria-label="Primary navigation">
    <div class="sidebar-heading border-bottom">
        <div class="sidebar-brand-row">
            <a href="<?php echo $homeUrl; ?>" class="brand-content text-decoration-none text-white" title="VMS Tracker Home">
                <img src="<?php echo BASE_URL; ?>assets/images/logo.png" alt="VMS Tracker Logo" class="vms-sidebar-logo">
                <span class="sidebar-brand-text fw-bold text-uppercase">VMS Tracker</span>
            </a>
            <button type="button"
                    class="btn btn-sm text-white sidebar-toggle-btn d-none d-md-inline-flex align-items-center justify-content-center"
                    aria-label="Collapse sidebar"
                    aria-controls="sidebar-wrapper"
                    aria-expanded="true"
                    title="Collapse Sidebar (Ctrl+B)">
                <i class="bi bi-chevron-left toggle-icon" aria-hidden="true"></i>
            </button>
            <button type="button"
                    class="btn btn-sm text-white sidebar-mobile-close d-md-none d-inline-flex align-items-center justify-content-center"
                    id="sidebarMobileClose"
                    aria-label="Close navigation menu"
                    title="Close Menu">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <div class="sidebar-role-badge nav-text">
            <i class="bi <?php echo $roleIcon; ?> me-1" aria-hidden="true"></i>
            <span><?php echo htmlspecialchars($roleLabel); ?></span>
        </div>
    </div>

    <nav class="list-group list-group-flush sidebar-nav-list" aria-label="<?php echo htmlspecialchars($roleLabel); ?> menu">
        <?php if ($sidebarRole === 'admin'): ?>
            <?php
                $adminItems = [
                    ['href' => BASE_URL . 'admin/dashboard.php',   'icon' => 'bi-speedometer2',   'label' => 'Dashboard',       'active' => str_contains($reqUri, 'admin/dashboard')],
                    ['href' => BASE_URL . 'admin/users.php',       'icon' => 'bi-people',         'label' => 'Users',           'active' => str_contains($reqUri, 'admin/user')],
                    ['href' => BASE_URL . 'admin/vehicles.php',    'icon' => 'bi-car-front',      'label' => 'Vehicles',        'active' => str_contains($reqUri, 'admin/vehicles')],
                    ['href' => BASE_URL . 'admin/services.php',    'icon' => 'bi-tools',          'label' => 'Service Records', 'active' => str_contains($reqUri, 'admin/services')],
                    ['href' => BASE_URL . 'admin/bookings.php',    'icon' => 'bi-calendar2-check','label' => 'Bookings',        'active' => str_contains($reqUri, 'admin/bookings'), 'badge_id' => 'sidebarPendingBookingsBadge', 'badge_count' => $sidebarPendingBookings],
                    ['href' => BASE_URL . 'admin/maintenance.php', 'icon' => 'bi-calendar-check', 'label' => 'Maintenance',     'active' => str_contains($reqUri, 'admin/maintenance')],
                    ['href' => BASE_URL . 'admin/reports.php',     'icon' => 'bi-graph-up',       'label' => 'Reports',         'active' => str_contains($reqUri, 'admin/report')],
                    ['href' => BASE_URL . 'admin/audit_logs.php',  'icon' => 'bi-journal-text',   'label' => 'Audit Logs',      'active' => str_contains($reqUri, 'admin/audit_logs')],
                    ['href' => BASE_URL . 'admin/settings.php',    'icon' => 'bi-gear',           'label' => 'Settings',        'active' => str_contains($reqUri, 'admin/settings') || $isSettingsActive],
                ];
            ?>
            <?php foreach ($adminItems as $item): ?>
                <a href="<?php echo $item['href']; ?>"
                   class="list-group-item list-group-item-action bg-transparent text-white border-0 vms-sidebar-link <?php echo $item['active'] ? 'active' : ''; ?>"
                   <?php echo $item['active'] ? 'aria-current="page"' : ''; ?>
                   data-bs-toggle="tooltip"
                   data-bs-placement="right"
                   title="<?php echo htmlspecialchars($item['label']); ?>">
                    <i class="bi <?php echo $item['icon']; ?> vms-nav-icon" aria-hidden="true"></i>
                    <span class="nav-text"><?php echo htmlspecialchars($item['label']); ?></span>
                    <?php if (!empty($item['badge_id'])): ?>
                        <span id="<?php echo $item['badge_id']; ?>"
                              class="badge bg-warning text-dark rounded-pill vms-nav-badge <?php echo ($item['badge_count'] ?? 0) > 0 ? '' : 'd-none'; ?>">
                            <?php echo (int) ($item['badge_count'] ?? 0); ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>

        <?php elseif ($sidebarRole === 'customer'): ?>
            <?php
                $customerItems = [
                    ['href' => BASE_URL . 'customer/dashboard.php', 'icon' => 'bi-speedometer2',  'label' => 'Dashboard',      'active' => str_contains($reqUri, 'customer/dashboard')],
                    ['href' => BASE_URL . 'customer/book.php',      'icon' => 'bi-calendar-plus', 'label' => 'Book a Service', 'active' => str_contains($reqUri, 'customer/book.php')],
                    ['href' => BASE_URL . 'customer/bookings.php',  'icon' => 'bi-broadcast',     'label' => 'Track Services', 'active' => str_contains($reqUri, 'customer/bookings') || str_contains($reqUri, 'customer/track'), 'badge_id' => 'sidebarCustomerActiveBadge', 'badge_count' => $sidebarActiveCustomerBookings, 'badge_class' => 'bg-info text-dark'],
                    ['href' => BASE_URL . 'notifications/index.php','icon' => 'bi-bell',          'label' => 'Notifications',  'active' => str_contains($reqUri, 'notifications')],
                    ['href' => BASE_URL . 'settings/index.php',     'icon' => 'bi-gear',          'label' => 'Settings',       'active' => $isSettingsActive],
                ];
            ?>
            <?php foreach ($customerItems as $item): ?>
                <a href="<?php echo $item['href']; ?>"
                   class="list-group-item list-group-item-action bg-transparent text-white border-0 vms-sidebar-link <?php echo $item['active'] ? 'active' : ''; ?>"
                   <?php echo $item['active'] ? 'aria-current="page"' : ''; ?>
                   data-bs-toggle="tooltip"
                   data-bs-placement="right"
                   title="<?php echo htmlspecialchars($item['label']); ?>">
                    <i class="bi <?php echo $item['icon']; ?> vms-nav-icon" aria-hidden="true"></i>
                    <span class="nav-text"><?php echo htmlspecialchars($item['label']); ?></span>
                    <?php if (!empty($item['badge_id'])): ?>
                        <span id="<?php echo $item['badge_id']; ?>"
                              class="badge <?php echo $item['badge_class'] ?? 'bg-warning text-dark'; ?> rounded-pill vms-nav-badge <?php echo ($item['badge_count'] ?? 0) > 0 ? '' : 'd-none'; ?>">
                            <?php echo (int) ($item['badge_count'] ?? 0); ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>

        <?php else: ?>
            <?php
                $ownerItems = [
                    ['href' => BASE_URL . 'dashboard/index.php',    'icon' => 'bi-speedometer2',   'label' => 'Dashboard',       'active' => str_contains($reqUri, '/dashboard/')],
                    ['href' => BASE_URL . 'vehicles/index.php',     'icon' => 'bi-car-front',      'label' => 'Vehicles',        'active' => str_contains($reqUri, '/vehicles/')],
                    ['href' => BASE_URL . 'services/index.php',     'icon' => 'bi-tools',          'label' => 'Service Records', 'active' => str_contains($reqUri, '/services/')],
                    ['href' => BASE_URL . 'bookings/index.php',     'icon' => 'bi-calendar2-check','label' => 'Bookings',        'active' => str_contains($reqUri, '/bookings/'), 'badge_id' => 'sidebarPendingBookingsBadge', 'badge_count' => $sidebarPendingBookings],
                    ['href' => BASE_URL . 'transactions/index.php', 'icon' => 'bi-receipt-cutoff', 'label' => 'Transactions',    'active' => str_contains($reqUri, '/transactions/')],
                    ['href' => BASE_URL . 'maintenance/index.php',  'icon' => 'bi-calendar-check', 'label' => 'Maintenance',     'active' => str_contains($reqUri, '/maintenance/')],
                    ['href' => BASE_URL . 'reports/index.php',      'icon' => 'bi-graph-up',       'label' => 'Reports',         'active' => str_contains($reqUri, '/reports/')],
                    ['href' => BASE_URL . 'settings/index.php',     'icon' => 'bi-gear',           'label' => 'Settings',        'active' => $isSettingsActive],
                ];
            ?>
            <?php foreach ($ownerItems as $item): ?>
                <a href="<?php echo $item['href']; ?>"
                   class="list-group-item list-group-item-action bg-transparent text-white border-0 vms-sidebar-link <?php echo $item['active'] ? 'active' : ''; ?>"
                   <?php echo $item['active'] ? 'aria-current="page"' : ''; ?>
                   data-bs-toggle="tooltip"
                   data-bs-placement="right"
                   title="<?php echo htmlspecialchars($item['label']); ?>">
                    <i class="bi <?php echo $item['icon']; ?> vms-nav-icon" aria-hidden="true"></i>
                    <span class="nav-text"><?php echo htmlspecialchars($item['label']); ?></span>
                    <?php if (!empty($item['badge_id'])): ?>
                        <span id="<?php echo $item['badge_id']; ?>"
                              class="badge bg-warning text-dark rounded-pill vms-nav-badge <?php echo ($item['badge_count'] ?? 0) > 0 ? '' : 'd-none'; ?>">
                            <?php echo (int) ($item['badge_count'] ?? 0); ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </nav>

    <div class="sidebar-footer mt-auto border-top">
        <a href="<?php echo BASE_URL; ?>auth/logout.php"
           class="list-group-item list-group-item-action bg-transparent border-0 vms-sidebar-link vms-sidebar-logout"
           data-bs-toggle="tooltip"
           data-bs-placement="right"
           title="Logout">
            <i class="bi bi-box-arrow-right vms-nav-icon" aria-hidden="true"></i>
            <span class="nav-text">Logout</span>
        </a>
    </div>
</aside>
