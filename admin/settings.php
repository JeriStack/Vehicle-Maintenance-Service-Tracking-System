<?php
// admin/settings.php
$pageTitle = 'Admin Settings';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../helpers/mail_helper.php';
requireAdmin();

use VMS\Core\Csrf;

$smtpHealth = MailHelper::checkSmtpConnection(1.0);
$adminEmail = '';
try {
    $pdo = Database::getInstance();
    $eStmt = $pdo->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
    $eStmt->execute([(int) $_SESSION['user_id']]);
    $adminEmail = (string) ($eStmt->fetchColumn() ?: 'admin@example.com');
} catch (Throwable) {
    $adminEmail = 'admin@example.com';
}
?>

<div class="row g-4">
    <div class="col-md-4">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="m-0 fw-bold text-dark"><i class="bi bi-person-badge me-2"></i>Personal Settings</h6>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-4">Manage your personal administrator profile, update your contact details, and change your password.</p>
                <div class="d-grid gap-2">
                    <a href="<?php echo BASE_URL; ?>settings/profile.php" class="btn btn-outline-primary text-start">
                        <i class="bi bi-person me-2"></i> Update Profile
                    </a>
                    <a href="<?php echo BASE_URL; ?>settings/password.php" class="btn btn-outline-secondary text-start">
                        <i class="bi bi-key me-2"></i> Change Password
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-8">
        <!-- Mailpit & Email Diagnostics Card -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                <h6 class="m-0 fw-bold text-dark"><i class="bi bi-envelope-at text-primary me-2"></i>Email Delivery &amp; Mailpit</h6>
                <?php if ($smtpHealth['reachable']): ?>
                    <span class="badge bg-success rounded-pill px-3"><i class="bi bi-check-circle me-1"></i>SMTP Online</span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark rounded-pill px-3"><i class="bi bi-exclamation-triangle me-1"></i>SMTP Offline (Log Fallback)</span>
                <?php endif; ?>
            </div>
            <div class="card-body p-4">
                <div class="row g-3 mb-4 small">
                    <div class="col-sm-6">
                        <div class="text-muted">Driver / Server</div>
                        <div class="fw-semibold text-dark">
                            <code><?php echo htmlspecialchars(MAIL_DRIVER); ?></code> — <code><?php echo htmlspecialchars(SMTP_HOST . ':' . SMTP_PORT); ?></code>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="text-muted">From Address</div>
                        <div class="fw-semibold text-dark"><?php echo htmlspecialchars(MAIL_FROM_NAME . ' <' . MAIL_FROM_ADDRESS . '>'); ?></div>
                    </div>
                    <div class="col-sm-6">
                        <div class="text-muted">Encryption / Auth</div>
                        <div class="fw-semibold text-dark">
                            <?php echo SMTP_ENCRYPTION !== '' ? strtoupper(htmlspecialchars(SMTP_ENCRYPTION)) : 'None (Local Mailpit)'; ?>
                            · <?php echo (SMTP_USER !== '' && SMTP_PASS !== '') ? 'Authenticated' : 'No Auth'; ?>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="text-muted">Mailpit Web Inbox</div>
                        <div>
                            <a href="<?php echo htmlspecialchars(MAILPIT_UI_URL); ?>" target="_blank" rel="noopener noreferrer" class="fw-semibold text-decoration-none">
                                <?php echo htmlspecialchars(MAILPIT_UI_URL); ?> <i class="bi bi-box-arrow-up-right ms-1"></i>
                            </a>
                        </div>
                    </div>
                </div>

                <?php if (!$smtpHealth['reachable']): ?>
                    <div class="alert alert-warning small py-2 mb-3">
                        <i class="bi bi-info-circle me-1"></i>
                        Mailpit is not currently listening on <code><?php echo htmlspecialchars(SMTP_HOST . ':' . SMTP_PORT); ?></code>.
                        Start it via <code>start_mailpit.bat</code> or <code>docker compose -f docker-compose.mailpit.yml up -d</code>. Until then, password resets and notifications safely log to <code>logs/mail.log</code>.
                    </div>
                <?php endif; ?>

                <form action="<?php echo BASE_URL; ?>actions/admin_mail_action.php" method="POST" class="row g-2 align-items-end border-top pt-3">
                    <?php echo Csrf::field(); ?>
                    <div class="col-sm-8">
                        <label for="test_email" class="form-label small fw-medium mb-1">Send Diagnostic Test Email</label>
                        <input type="email" class="form-control form-control-sm" id="test_email" name="test_email" value="<?php echo htmlspecialchars($adminEmail); ?>" required>
                    </div>
                    <div class="col-sm-4">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-send me-1"></i> Send Test Email
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="m-0 fw-bold text-dark"><i class="bi bi-sliders me-2"></i>System Configuration</h6>
            </div>
            <div class="card-body p-4">
                <p class="text-muted small mb-0">
                    Core environment settings (database, WebSocket, and Mailpit/SMTP) are managed via <code>.env</code>, <code>config/constants.php</code>, <code>config/database.php</code>, and <code>config/mail.php</code>.
                </p>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
