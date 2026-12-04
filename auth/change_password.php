<?php
// auth/change_password.php
$pageTitle = 'Change Password';
require_once __DIR__ . '/../includes/header.php';

use VMS\Core\Csrf;

requireLogin();

$cancelUrl = isAdmin() ? BASE_URL . 'admin/settings.php' : BASE_URL . 'settings/index.php';
$csrfField = Csrf::field();
?>

<div class="row justify-content-center mt-4">
    <div class="col-md-6">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-3">
                <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-shield-lock me-2 text-primary"></i>Change Password</h5>
            </div>
            <div class="card-body p-4">
                <form action="<?php echo BASE_URL; ?>actions/profile_action.php" method="POST">
                    <?php echo $csrfField; ?>
                    <input type="hidden" name="action" value="update_password">

                    <div class="mb-3">
                        <label for="current_password" class="form-label fw-medium">Current Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control has-password-toggle" id="current_password" name="current_password" autocomplete="current-password" required>
                            <button type="button" class="password-toggle-btn" data-password-toggle data-target="#current_password" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="new_password" class="form-label fw-medium">New Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control has-password-toggle" id="new_password" name="new_password" autocomplete="new-password" required minlength="8">
                            <button type="button" class="password-toggle-btn" data-password-toggle data-target="#new_password" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div class="form-text">Minimum 8 characters. Updating your password signs out other remembered devices.</div>
                    </div>
                    <div class="mb-4">
                        <label for="confirm_password" class="form-label fw-medium">Confirm New Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control has-password-toggle" id="confirm_password" name="confirm_password" autocomplete="new-password" required minlength="8">
                            <button type="button" class="password-toggle-btn" data-password-toggle data-target="#confirm_password" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between">
                        <a href="<?php echo $cancelUrl; ?>" class="btn btn-outline-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-lock me-1"></i> Update Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="<?php echo BASE_URL; ?>assets/js/password-toggle.js"></script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
