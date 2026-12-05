<?php
// auth/login.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

use VMS\Core\Csrf;
use VMS\Security\RememberMeService;

// Redirect to dashboard if already logged in (including via valid Remember Me token)
requireGuest();

$csrfField = Csrf::field();
$rememberedEmail = RememberMeService::getRememberedEmail();
$rememberChecked = $rememberedEmail !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo APP_NAME; ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/style.css'); ?>" rel="stylesheet">
</head>
<body class="auth-split-page">
    <div class="auth-split-shell">
        <!-- Left Panel: Brand & Product Showcase -->
        <aside class="auth-split-brand" aria-label="About VMS Tracker">
            <div class="auth-split-brand-inner">
                <div class="auth-split-brand-top">
                    <div class="auth-split-brand-mark">
                        <img src="<?php echo BASE_URL; ?>assets/images/logo.png" alt="VMS Tracker Logo" class="auth-split-logo">
                        <span class="auth-split-brand-name">VMS TRACKER</span>
                    </div>
                </div>

                <div class="auth-split-hero">
                    <span class="auth-split-eyebrow">
                        <i class="bi bi-speedometer2" aria-hidden="true"></i>
                        Vehicle Maintenance &amp; Service Platform
                    </span>
                    <h1 class="auth-split-headline">
                        Keep every vehicle &amp; service <span class="auth-split-headline-accent">right on schedule.</span>
                    </h1>
                    <p class="auth-split-lead">
                        Manage fleet records, track 7-stage repair progress in real time, and stay ahead of maintenance milestones from one workspace.
                    </p>

                    <ul class="auth-split-features">
                        <li class="auth-split-feature">
                            <span class="auth-split-feature-icon" aria-hidden="true">
                                <i class="bi bi-shield-check"></i>
                            </span>
                            <div class="auth-split-feature-body">
                                <strong>Dedicated Role Portals</strong>
                                <span class="auth-split-feature-desc">For Admins, Shop Owners, and Customers.</span>
                            </div>
                        </li>
                        <li class="auth-split-feature">
                            <span class="auth-split-feature-icon" aria-hidden="true">
                                <i class="bi bi-calendar2-check"></i>
                            </span>
                            <div class="auth-split-feature-body">
                                <strong>Live Booking &amp; Tracking</strong>
                                <span class="auth-split-feature-desc">Real-time updates from drop-off to ready for pickup.</span>
                            </div>
                        </li>
                        <li class="auth-split-feature">
                            <span class="auth-split-feature-icon" aria-hidden="true">
                                <i class="bi bi-bell"></i>
                            </span>
                            <div class="auth-split-feature-body">
                                <strong>Smart Maintenance Alerts</strong>
                                <span class="auth-split-feature-desc">Automated date &amp; odometer reminders before services lapse.</span>
                            </div>
                        </li>
                    </ul>
                </div>

                <div class="auth-split-brand-footer">
                    <span>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
        </aside>

        <!-- Right Panel: Sign-In Form -->
        <main class="auth-split-form-panel">
            <div class="auth-split-form-wrap">
                <div class="auth-split-mobile-brand">
                    <img src="<?php echo BASE_URL; ?>assets/images/logo.png" alt="VMS Tracker Logo" class="auth-split-mobile-logo">
                    <span>VMS TRACKER</span>
                </div>

                <header class="auth-split-form-header">
                    <h2 class="auth-split-form-title">Welcome back</h2>
                    <p class="auth-split-form-subtitle">Sign in to your account to continue</p>
                </header>

                <?php require_once __DIR__ . '/../includes/flash.php'; displayFlashMessages(); ?>

                <form action="<?php echo BASE_URL; ?>actions/login_action.php" method="POST" class="auth-form auth-split-form">
                    <?php echo $csrfField; ?>

                    <div class="mb-3">
                        <label for="email" class="form-label">Email address</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-envelope" aria-hidden="true"></i></span>
                            <input
                                type="email"
                                class="form-control"
                                id="email"
                                name="email"
                                placeholder="name@example.com"
                                autocomplete="email"
                                value="<?php echo htmlspecialchars($rememberedEmail, ENT_QUOTES, 'UTF-8'); ?>"
                                required
                                <?php echo $rememberChecked ? '' : 'autofocus'; ?>
                            >
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-lock" aria-hidden="true"></i></span>
                            <input
                                type="password"
                                class="form-control has-password-toggle"
                                id="password"
                                name="password"
                                placeholder="Enter your password"
                                autocomplete="current-password"
                                required
                                <?php echo $rememberChecked ? 'autofocus' : ''; ?>
                            >
                            <button type="button" class="password-toggle-btn" data-password-toggle data-target="#password" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div class="form-check mb-0" title="Stay signed in and remember your email on this device">
                            <input class="form-check-input" type="checkbox" name="remember_me" id="remember_me" value="1" <?php echo $rememberChecked ? 'checked' : ''; ?>>
                            <label class="form-check-label small user-select-none" for="remember_me">
                                Remember me
                            </label>
                        </div>
                        <a href="<?php echo BASE_URL; ?>auth/forgot_password.php" class="auth-split-link small text-decoration-none">Forgot password?</a>
                    </div>

                    <div class="d-grid mb-4">
                        <button type="submit" class="auth-btn auth-split-submit text-white">
                            <span>Sign In</span>
                            <i class="bi bi-arrow-right" aria-hidden="true"></i>
                        </button>
                    </div>
                </form>

                <div class="auth-split-divider" aria-hidden="true"></div>

                <div class="text-center">
                    <p class="auth-split-footer-text mb-0">
                        Don't have an account?
                        <a href="register.php" class="auth-split-link text-decoration-none fw-semibold">Register here</a>
                    </p>
                </div>
            </div>
        </main>
    </div>
    <!-- Bootstrap 5 JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/password-toggle.js"></script>
</body>
</html>
