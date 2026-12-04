<?php
// settings/index.php
$pageTitle = 'Settings';
require_once __DIR__ . '/../includes/header.php';

use VMS\Core\Csrf;
use VMS\Security\RememberMeService;

$userId = (int) $_SESSION['user_id'];
$role = (string) ($_SESSION['role'] ?? 'user');
$isOwner = ($role === 'user');
$isAdmin = ($role === 'admin');
$isCustomer = ($role === 'customer');
$roleLabel = $isAdmin ? 'Administrator' : ($isCustomer ? 'Customer' : 'Shop / Vehicle Owner');

$user = ['full_name' => '', 'email' => '', 'phone' => '', 'created_at' => date('Y-m-d')];
$prefs = ['default_service_interval' => 6, 'default_mileage_interval' => 5000, 'preferred_service_provider' => ''];
$notifs = [
    'reminder_days' => 7,
    'maintenance_reminder' => 1,
    'registration_reminder' => 1,
    'service_due_reminder' => 1,
    'overdue_reminder' => 1,
    'email_notifications' => 1,
    'push_notifications' => 1,
];
$rememberedDevicesCount = 0;

try {
    $pdo = Database::getInstance();

    // 1. Get User Profile
    $stmtU = $pdo->prepare("SELECT full_name, email, phone, created_at FROM users WHERE id = ?");
    $stmtU->execute([$userId]);
    $uRow = $stmtU->fetch();
    if ($uRow) {
        $user = $uRow;
    }

    // 2. Get Vehicle Preferences (primarily for Shop / Vehicle Owners)
    $stmtP = $pdo->prepare("SELECT * FROM vehicle_preferences WHERE user_id = ?");
    $stmtP->execute([$userId]);
    $pRow = $stmtP->fetch();
    if (!$pRow) {
        $pdo->prepare("INSERT IGNORE INTO vehicle_preferences (user_id) VALUES (?)")->execute([$userId]);
        $stmtP->execute([$userId]);
        $pRow = $stmtP->fetch();
    }
    if ($pRow) {
        $prefs = $pRow;
    }

    // 3. Get Notification Settings
    $stmtN = $pdo->prepare("SELECT * FROM notification_settings WHERE user_id = ?");
    $stmtN->execute([$userId]);
    $nRow = $stmtN->fetch();
    if (!$nRow) {
        $pdo->prepare("INSERT IGNORE INTO notification_settings (user_id) VALUES (?)")->execute([$userId]);
        $stmtN->execute([$userId]);
        $nRow = $stmtN->fetch();
    }
    if ($nRow) {
        $notifs = $nRow;
    }

    // 4. Count active Remember Me devices
    $rememberedDevicesCount = RememberMeService::countActiveTokensForUser($pdo, $userId);

} catch (PDOException $e) {
    error_log("Settings Load Error: " . $e->getMessage(), 3, __DIR__ . '/../logs/app.log');
    $_SESSION['flash_error'] = "Failed to load settings.";
}

$csrfField = Csrf::field();
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h1 class="h3 mb-0 text-dark fw-bold"><i class="bi bi-gear text-secondary me-2"></i>Settings</h1>
    <?php if ($isAdmin): ?>
        <a href="<?php echo BASE_URL; ?>admin/settings.php" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-sliders me-1"></i> Admin System &amp; Mailpit Settings
        </a>
    <?php endif; ?>
</div>

<div class="vms-settings-layout" id="settingsLayout">
    <aside class="vms-settings-nav-panel mb-4" id="settingsNavPanel" aria-label="Settings navigation">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-2 px-3 d-flex align-items-center justify-content-between vms-settings-nav-header">
                <span class="small fw-semibold text-muted text-uppercase settings-nav-label">Menu</span>
                <button type="button"
                        class="btn btn-sm btn-link text-muted p-1 vms-settings-toggle-btn"
                        id="settingsPanelToggle"
                        aria-expanded="true"
                        aria-controls="v-pills-tab"
                        title="Minimize settings menu"
                        aria-label="Minimize settings menu">
                    <i class="bi bi-chevron-left settings-toggle-icon" aria-hidden="true"></i>
                </button>
            </div>
            <div class="card-body p-0">
                <div class="nav flex-column nav-pills p-3 gap-2 vms-settings-pills" id="v-pills-tab" role="tablist" aria-orientation="vertical">
                    <button class="nav-link active text-start py-3 d-flex align-items-center" id="v-pills-profile-tab" data-bs-toggle="pill" data-bs-target="#v-pills-profile" type="button" role="tab" data-settings-tooltip="Account Profile" title="Account Profile">
                        <i class="bi bi-person fs-6 flex-shrink-0"></i>
                        <span class="ms-2 settings-nav-label">Account Profile</span>
                    </button>
                    <?php if ($isOwner): ?>
                        <button class="nav-link text-start py-3 d-flex align-items-center" id="v-pills-preferences-tab" data-bs-toggle="pill" data-bs-target="#v-pills-preferences" type="button" role="tab" data-settings-tooltip="Service Preferences" title="Service Preferences">
                            <i class="bi bi-sliders fs-6 flex-shrink-0"></i>
                            <span class="ms-2 settings-nav-label">Service Preferences</span>
                        </button>
                    <?php endif; ?>
                    <button class="nav-link text-start py-3 d-flex align-items-center" id="v-pills-notifications-tab" data-bs-toggle="pill" data-bs-target="#v-pills-notifications" type="button" role="tab" data-settings-tooltip="Notifications" title="Notifications">
                        <i class="bi bi-bell fs-6 flex-shrink-0"></i>
                        <span class="ms-2 settings-nav-label">Notifications</span>
                    </button>
                    <a href="<?php echo BASE_URL; ?>auth/change_password.php" class="nav-link text-start py-3 text-dark d-flex align-items-center" data-settings-tooltip="Security" title="Security">
                        <i class="bi bi-shield-lock fs-6 flex-shrink-0"></i>
                        <span class="ms-2 settings-nav-label">Security</span>
                    </a>
                </div>
            </div>
        </div>
    </aside>

    <div class="vms-settings-content mb-4">
        <div class="tab-content" id="v-pills-tabContent">

            <!-- Account Profile -->
            <div class="tab-pane fade show active" id="v-pills-profile" role="tabpanel" aria-labelledby="v-pills-profile-tab">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                        <h6 class="m-0 fw-bold text-dark">Account Profile</h6>
                        <span class="badge <?php echo $isAdmin ? 'bg-primary' : ($isCustomer ? 'bg-info text-dark' : 'bg-secondary'); ?> rounded-pill px-3">
                            <?php echo htmlspecialchars($roleLabel); ?>
                        </span>
                    </div>
                    <div class="card-body p-4">
                        <form action="<?php echo BASE_URL; ?>actions/settings_action.php" method="POST">
                            <?php echo $csrfField; ?>
                            <input type="hidden" name="action" value="update_profile">

                            <div class="mb-3">
                                <label for="settings_full_name" class="form-label fw-medium">Full Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="settings_full_name" name="full_name" maxlength="100" value="<?php echo htmlspecialchars((string) ($user['full_name'] ?? '')); ?>" required>
                            </div>
                            <div class="mb-3">
                                <label for="settings_email" class="form-label fw-medium">Email Address <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" id="settings_email" name="email" value="<?php echo htmlspecialchars((string) ($user['email'] ?? '')); ?>" required>
                            </div>
                            <div class="mb-3">
                                <label for="settings_phone" class="form-label fw-medium">Phone Number</label>
                                <input type="tel" class="form-control" id="settings_phone" name="phone" maxlength="25" value="<?php echo htmlspecialchars((string) ($user['phone'] ?? '')); ?>" placeholder="e.g., 09171234567">
                                <div class="form-text">
                                    <?php if ($isOwner): ?>
                                        Shown to customers on service booking and tracking pages.
                                    <?php elseif ($isCustomer): ?>
                                        Used by shop owners to contact you about bookings and billing.
                                    <?php else: ?>
                                        Administrator contact number.
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-medium text-muted">Account Created</label>
                                <div class="text-dark"><?php echo date('F d, Y', strtotime((string) ($user['created_at'] ?? 'now'))); ?></div>
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Profile</button>
                        </form>
                    </div>
                </div>

                <!-- Remembered Devices / Persistent Login Control -->
                <div class="card shadow-sm border-0 mt-4">
                    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                        <h6 class="m-0 fw-bold text-dark"><i class="bi bi-shield-check text-primary me-2"></i>Remembered Devices</h6>
                        <span class="badge bg-secondary rounded-pill"><?php echo $rememberedDevicesCount; ?> active</span>
                    </div>
                    <div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <div>
                            <div class="fw-medium text-dark">Persistent "Remember Me" Logins</div>
                            <p class="small text-muted mb-0">
                                <?php if ($rememberedDevicesCount > 0): ?>
                                    You currently have <strong><?php echo $rememberedDevicesCount; ?></strong> remembered browser session(s) active.
                                <?php else: ?>
                                    No browsers currently hold a persistent Remember Me token for your account.
                                <?php endif; ?>
                            </p>
                        </div>
                        <form action="<?php echo BASE_URL; ?>actions/profile_action.php" method="POST">
                            <?php echo $csrfField; ?>
                            <input type="hidden" name="action" value="revoke_remember_tokens">
                            <button type="submit" class="btn btn-outline-danger btn-sm" <?php echo $rememberedDevicesCount === 0 ? 'disabled' : ''; ?>>
                                <i class="bi bi-box-arrow-right me-1"></i> Forget All Devices
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <?php if ($isOwner): ?>
            <!-- Service Preferences (Shop / Vehicle Owner) -->
            <div class="tab-pane fade" id="v-pills-preferences" role="tabpanel" aria-labelledby="v-pills-preferences-tab">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white border-bottom py-3">
                        <h6 class="m-0 fw-bold text-dark">Vehicle &amp; Service Preferences</h6>
                    </div>
                    <div class="card-body p-4">
                        <form action="<?php echo BASE_URL; ?>actions/settings_action.php" method="POST">
                            <?php echo $csrfField; ?>
                            <input type="hidden" name="action" value="update_preferences">

                            <div class="alert alert-info py-2 small mb-4">
                                These values act as defaults when creating new service records.
                            </div>

                            <div class="row mb-3">
                                <div class="col-md-6 mb-3 mb-md-0">
                                    <label for="default_service_interval" class="form-label fw-medium">Default Service Interval (Months)</label>
                                    <input type="number" class="form-control" id="default_service_interval" name="default_service_interval" value="<?php echo htmlspecialchars((string) ($prefs['default_service_interval'] ?? 6)); ?>" min="1" max="60" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="default_mileage_interval" class="form-label fw-medium">Default Mileage Interval (km)</label>
                                    <input type="number" class="form-control" id="default_mileage_interval" name="default_mileage_interval" value="<?php echo htmlspecialchars((string) ($prefs['default_mileage_interval'] ?? 5000)); ?>" min="500" step="500" required>
                                </div>
                            </div>
                            <div class="mb-4">
                                <label for="preferred_service_provider" class="form-label fw-medium">Preferred Service Provider</label>
                                <input type="text" class="form-control" id="preferred_service_provider" name="preferred_service_provider" value="<?php echo htmlspecialchars((string) ($prefs['preferred_service_provider'] ?? '')); ?>" placeholder="E.g. Bob's Auto Shop">
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Preferences</button>
                        </form>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Notifications -->
            <div class="tab-pane fade" id="v-pills-notifications" role="tabpanel" aria-labelledby="v-pills-notifications-tab">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white border-bottom py-3">
                        <h6 class="m-0 fw-bold text-dark">Notification Settings</h6>
                    </div>
                    <div class="card-body p-4">
                        <form action="<?php echo BASE_URL; ?>actions/settings_action.php" method="POST">
                            <?php echo $csrfField; ?>
                            <input type="hidden" name="action" value="update_notifications">

                            <?php if ($isOwner): ?>
                                <h6 class="fw-bold mb-3">Reminder Timing</h6>
                                <div class="mb-4" style="max-width: 280px;">
                                    <label for="reminder_days" class="form-label fw-medium">Notify me</label>
                                    <div class="input-group">
                                        <input type="number" class="form-control" id="reminder_days" name="reminder_days" value="<?php echo htmlspecialchars((string) ($notifs['reminder_days'] ?? 7)); ?>" min="1" max="90" required>
                                        <span class="input-group-text">days before due</span>
                                    </div>
                                </div>

                                <h6 class="fw-bold mb-3 border-top pt-4">In-App Maintenance Alerts</h6>
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="maintenance_reminder" name="maintenance_reminder" value="1" <?php echo !empty($notifs['maintenance_reminder']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="maintenance_reminder">Upcoming Maintenance Reminders</label>
                                </div>
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="registration_reminder" name="registration_reminder" value="1" <?php echo !empty($notifs['registration_reminder']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="registration_reminder">Registration Expiry Reminders</label>
                                </div>
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="service_due_reminder" name="service_due_reminder" value="1" <?php echo !empty($notifs['service_due_reminder']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="service_due_reminder">Service Due Today Alerts</label>
                                </div>
                                <div class="form-check form-switch mb-4">
                                    <input class="form-check-input" type="checkbox" id="overdue_reminder" name="overdue_reminder" value="1" <?php echo !empty($notifs['overdue_reminder']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="overdue_reminder">Overdue Service Alerts</label>
                                </div>
                            <?php else: ?>
                                <input type="hidden" name="reminder_days" value="<?php echo (int) ($notifs['reminder_days'] ?? 7); ?>">
                                <input type="hidden" name="maintenance_reminder" value="1">
                                <input type="hidden" name="registration_reminder" value="1">
                                <input type="hidden" name="service_due_reminder" value="1">
                                <input type="hidden" name="overdue_reminder" value="1">
                            <?php endif; ?>

                            <h6 class="fw-bold mb-3 <?php echo $isOwner ? 'border-top pt-4' : ''; ?>">Delivery Channels</h6>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="email_notifications" name="email_notifications" value="1" <?php echo !empty($notifs['email_notifications']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="email_notifications">
                                    <?php echo $isCustomer ? 'Email Notifications (Booking Confirmations, Live Milestones &amp; Payment Receipts)' : 'Send Email Notifications'; ?>
                                </label>
                            </div>
                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" id="push_notifications" name="push_notifications" value="1" <?php echo !empty($notifs['push_notifications']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="push_notifications">Real-Time In-App Push Alerts (WebSocket)</label>
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Notifications</button>
                        </form>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // 1. Activate tab matching URL hash (e.g., #v-pills-notifications after saving)
    if (window.location.hash && window.bootstrap && bootstrap.Tab) {
        const trigger = document.querySelector('#v-pills-tab [data-bs-target="' + window.location.hash + '"]');
        if (trigger) {
            new bootstrap.Tab(trigger).show();
        }
    }

    // 2. Collapsible Settings Navigation Panel
    const layout = document.getElementById('settingsLayout');
    const toggleBtn = document.getElementById('settingsPanelToggle');
    if (!layout || !toggleBtn) return;

    const STORAGE_KEY = 'vms_settings_nav_minimized';
    const icon = toggleBtn.querySelector('.settings-toggle-icon');

    let tooltips = [];
    if (window.bootstrap && bootstrap.Tooltip) {
        document.querySelectorAll('#v-pills-tab [data-settings-tooltip]').forEach(function (el) {
            tooltips.push(new bootstrap.Tooltip(el, {
                title: el.getAttribute('data-settings-tooltip') || '',
                placement: 'right',
                trigger: 'hover'
            }));
        });
    }

    function applyMinimized(minimized) {
        layout.classList.toggle('is-minimized', minimized);
        toggleBtn.setAttribute('aria-expanded', minimized ? 'false' : 'true');
        toggleBtn.title = minimized ? 'Expand settings menu' : 'Minimize settings menu';
        toggleBtn.setAttribute('aria-label', toggleBtn.title);

        if (icon) {
            icon.classList.toggle('bi-chevron-left', !minimized);
            icon.classList.toggle('bi-chevron-right', minimized);
        }

        const enableTooltips = minimized && window.innerWidth >= 768;
        tooltips.forEach(function (t) {
            if (enableTooltips) {
                t.enable();
            } else {
                t.hide();
                t.disable();
            }
        });
    }

    let initial = false;
    try {
        initial = localStorage.getItem(STORAGE_KEY) === 'true';
    } catch (e) {}
    applyMinimized(initial);

    toggleBtn.addEventListener('click', function () {
        const next = !layout.classList.contains('is-minimized');
        try {
            localStorage.setItem(STORAGE_KEY, next ? 'true' : 'false');
        } catch (e) {}
        applyMinimized(next);
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
