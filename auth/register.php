<?php
// auth/register.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

// Redirect to dashboard if already logged in
requireGuest();

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - <?php echo APP_NAME; ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/style.css'); ?>" rel="stylesheet">
</head>
<body class="auth-page">
    <div class="auth-card register-card">
        <div class="auth-header">
            <img src="<?php echo BASE_URL; ?>assets/images/logo.png" alt="VMS Tracker Logo" class="img-fluid auth-logo">
            <h4 class="auth-title">VMS Tracker</h4>
            <p class="auth-subtitle">Create a new account</p>
        </div>
        
        <?php require_once __DIR__ . '/../includes/flash.php'; displayFlashMessages(); ?>
        
        <form action="<?php echo BASE_URL; ?>actions/register_action.php" method="POST" class="auth-form">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">

            <div class="mb-3">
                <label class="form-label">Account Type</label>
                <div class="row g-2">
                    <div class="col-6">
                        <input type="radio" class="btn-check" name="account_type" id="typeOwner" value="user" checked>
                        <label class="btn btn-outline-light w-100 py-2 small" for="typeOwner">
                            <i class="bi bi-shop me-1"></i> Shop / Vehicle Owner
                        </label>
                    </div>
                    <div class="col-6">
                        <input type="radio" class="btn-check" name="account_type" id="typeCustomer" value="customer">
                        <label class="btn btn-outline-light w-100 py-2 small" for="typeCustomer">
                            <i class="bi bi-person-badge me-1"></i> Customer
                        </label>
                    </div>
                </div>
            </div>
            
            <div class="mb-3">
                <label for="full_name" class="form-label">Full Name</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-person"></i></span>
                    <input type="text" class="form-control" id="full_name" name="full_name" required autofocus>
                </div>
            </div>
            
            <div class="mb-3">
                <label for="email" class="form-label">Email address</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                    <input type="email" class="form-control" id="email" name="email" required>
                </div>
            </div>
            
            <div class="mb-3">
                <label for="phone" class="form-label">Phone Number</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                    <input type="text" class="form-control" id="phone" name="phone">
                </div>
            </div>
            
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-lock"></i></span>
                    <input type="password" class="form-control has-password-toggle" id="password" name="password" required minlength="8">
                    <button type="button" class="password-toggle-btn" data-password-toggle data-target="#password" aria-label="Show password" aria-pressed="false">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="form-text mt-1 text-muted small">Password must be at least 8 characters long.</div>
            </div>
            
            <div class="mb-4">
                <label for="password_confirm" class="form-label">Confirm Password</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-lock-fill"></i></span>
                    <input type="password" class="form-control has-password-toggle" id="password_confirm" name="password_confirm" required minlength="8">
                    <button type="button" class="password-toggle-btn" data-password-toggle data-target="#password_confirm" aria-label="Show password" aria-pressed="false">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            
            <div class="d-grid mt-4 mb-4">
                <button type="submit" class="auth-btn text-white">Register</button>
            </div>
        </form>
        
        <div class="text-center">
            <p class="text-muted mb-0">Already have an account? <a href="login.php" class="text-decoration-none fw-semibold">Login here</a></p>
        </div>
    </div>
    <!-- Bootstrap 5 JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/password-toggle.js"></script>
</body>
</html>
