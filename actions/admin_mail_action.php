<?php
// actions/admin_mail_action.php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../helpers/mail_helper.php';

use VMS\Core\Csrf;
use VMS\Security\EmailNormalizer;

requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . BASE_URL . "admin/settings.php");
    exit;
}

if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
    $_SESSION['flash_error'] = "Invalid request or security token expired. Please try again.";
    header("Location: " . BASE_URL . "admin/settings.php");
    exit;
}

$recipient = EmailNormalizer::normalize((string) ($_POST['test_email'] ?? ''));
if ($recipient === '' || !EmailNormalizer::isValid($recipient)) {
    $_SESSION['flash_error'] = "Please enter a valid recipient email address for the test email.";
    header("Location: " . BASE_URL . "admin/settings.php");
    exit;
}

$result = MailHelper::sendTestEmail($recipient, (string) ($_SESSION['user_name'] ?? 'Administrator'));

if ($result['mode'] === 'smtp') {
    $_SESSION['flash_success'] = "Test email delivered to {$recipient} via " . SMTP_HOST . ":" . SMTP_PORT . "! Open Mailpit at " . MAILPIT_UI_URL . " to inspect it.";
} elseif ($result['mode'] === 'log') {
    $_SESSION['flash_error'] = "Mailpit SMTP (" . SMTP_HOST . ":" . SMTP_PORT . ") is currently offline. Start Mailpit (start_mailpit.bat) and try again — the test email was saved to logs/mail.log as a fallback.";
} else {
    $_SESSION['flash_success'] = $result['message'];
}

header("Location: " . BASE_URL . "admin/settings.php");
exit;
