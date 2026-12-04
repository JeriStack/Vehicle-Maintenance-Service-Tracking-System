<?php
// helpers/mail_helper.php
require_once __DIR__ . '/../config/app.php';

class MailHelper {

    /**
     * Send an email using configured driver (SMTP / Mailpit, PHP mail(), or log fallback).
     *
     * @param string      $to           Recipient email address
     * @param string      $toName       Recipient display name
     * @param string      $subject      Email subject line
     * @param string      $htmlBody     HTML email content
     * @param string      $plainText    Optional plain-text alternative (auto-derived if empty)
     * @param array|null  $smtpOverride Optional runtime SMTP config override (useful for tests/diagnostics)
     * @return array{success: bool, mode: string, message: string}
     */
    public static function send($to, $toName, $subject, $htmlBody, $plainText = '', ?array $smtpOverride = null) {
        $driver     = $smtpOverride['driver'] ?? MAIL_DRIVER;
        $host       = $smtpOverride['host'] ?? SMTP_HOST;
        $port       = (int) ($smtpOverride['port'] ?? SMTP_PORT);
        $user       = (string) ($smtpOverride['user'] ?? SMTP_USER);
        $pass       = (string) ($smtpOverride['pass'] ?? SMTP_PASS);
        $encryption = strtolower(trim((string) ($smtpOverride['encryption'] ?? SMTP_ENCRYPTION)));
        $fromEmail  = (string) ($smtpOverride['from_address'] ?? (MAIL_FROM_ADDRESS ?: ($user ?: 'noreply@vms.local')));
        $fromName   = (string) ($smtpOverride['from_name'] ?? (MAIL_FROM_NAME ?: 'VMS Tracker'));

        // Prevent CRLF header injection
        $to        = self::sanitizeHeaderValue((string) $to);
        $toName    = self::sanitizeHeaderValue((string) $toName);
        $fromEmail = self::sanitizeHeaderValue($fromEmail);
        $fromName  = self::sanitizeHeaderValue($fromName);
        $subject   = self::sanitizeHeaderValue((string) $subject);

        $plain = trim((string) $plainText);
        if ($plain === '') {
            $plain = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</tr>'], "\n", (string) $htmlBody)), ENT_QUOTES, 'UTF-8'));
        }

        // 1. SMTP delivery (supports unauthenticated local Mailpit 127.0.0.1:1025 AND authenticated TLS/SSL SMTP)
        if ($driver === 'smtp' && $host !== '' && $port > 0) {
            try {
                $result = self::sendSmtp([
                    'host'       => $host,
                    'port'       => $port,
                    'user'       => $user,
                    'pass'       => $pass,
                    'encryption' => $encryption,
                ], $to, $toName, $fromEmail, $fromName, $subject, (string) $htmlBody, $plain);

                if ($result === true) {
                    $via = ($host === '127.0.0.1' || $host === 'localhost') && $port === 1025 ? 'Mailpit SMTP' : 'SMTP';
                    self::logMail("SENT via {$via} ({$host}:{$port}) to {$to} [Subject: {$subject}]");
                    return [
                        'success' => true,
                        'mode'    => 'smtp',
                        'message' => "Email delivered via {$via} ({$host}:{$port})."
                    ];
                }
            } catch (\Throwable $e) {
                self::logMail("SMTP Failed ({$host}:{$port} - {$e->getMessage()}). Falling back to logs/mail.log.");
            }
        }

        // 2. PHP native mail() driver
        if ($driver === 'mail') {
            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Content-type: text/html; charset=UTF-8\r\n";
            $headers .= "From: {$fromName} <{$fromEmail}>\r\n";
            $headers .= "Reply-To: {$fromEmail}\r\n";
            $headers .= "X-Mailer: PHP/" . phpversion();

            $sent = @mail($to, $subject, (string) $htmlBody, $headers);
            if ($sent) {
                self::logMail("SENT via native mail() to {$to} [Subject: {$subject}]");
                return ['success' => true, 'mode' => 'mail', 'message' => 'Email sent via PHP mail().'];
            }
        }

        // 3. Fallback / Dev Mode: Persist to logs/mail.log so flows never break when Mailpit is offline
        self::logMail("LOGGED (fallback) to {$to} [Subject: {$subject}]\n{$plain}");
        return [
            'success' => true,
            'mode'    => 'log',
            'message' => 'SMTP server unreachable or in log mode; email saved to logs/mail.log.'
        ];
    }

    /**
     * Check whether optional notification emails are enabled for a given user (defaults to true).
     */
    public static function isEmailEnabledForUser(PDO $pdo, int $userId): bool {
        try {
            $stmt = $pdo->prepare("SELECT email_notifications FROM notification_settings WHERE user_id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $val = $stmt->fetchColumn();
            return $val === false ? true : ((int) $val === 1);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Check whether the configured SMTP server (e.g., Mailpit on 127.0.0.1:1025) is reachable.
     *
     * @return array{reachable: bool, host: string, port: int, banner: string}
     */
    public static function checkSmtpConnection(float $timeout = 1.5, ?array $smtpOverride = null): array {
        $host = (string) ($smtpOverride['host'] ?? SMTP_HOST);
        $port = (int) ($smtpOverride['port'] ?? SMTP_PORT);

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if (!$socket) {
            return [
                'reachable' => false,
                'host'      => $host,
                'port'      => $port,
                'banner'    => $errstr ?: "Connection refused ({$errno})",
            ];
        }

        stream_set_timeout($socket, (int) ceil($timeout));
        $banner = trim((string) @fgets($socket, 512));
        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);

        return [
            'reachable' => str_starts_with($banner, '220'),
            'host'      => $host,
            'port'      => $port,
            'banner'    => $banner,
        ];
    }

    /**
     * Send a branded Password Reset Email (with safe escaping and plain-text alternative).
     */
    public static function sendPasswordReset($toEmail, $recipientName, $resetLink) {
        $appName = APP_NAME;
        $subject = "Password Reset Request - {$appName}";

        $safeName  = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars((string) $toEmail, ENT_QUOTES, 'UTF-8');
        $safeLink  = htmlspecialchars((string) $resetLink, ENT_QUOTES, 'UTF-8');

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Hello, {$safeName}!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                We received a request to reset the password for your account associated with <strong>{$safeEmail}</strong>.
            </p>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                Click the button below to choose a new password. This link is single-use and expires in <strong>60 minutes</strong>.
            </p>
            <div style="text-align: center; margin: 30px 0;">
                <a href="{$safeLink}" style="background: linear-gradient(135deg, #0ea5e9, #0284c7); color: #ffffff; padding: 14px 28px; text-decoration: none; border-radius: 8px; font-weight: 600; font-size: 15px; display: inline-block;">
                    Reset Password
                </a>
            </div>
            <p style="font-size: 13px; color: #64748b; line-height: 1.5;">
                If the button above does not work, copy and paste this URL into your browser:<br>
                <a href="{$safeLink}" style="color: #0284c7; word-break: break-all;">{$safeLink}</a>
            </p>
            <hr style="border: none; border-top: 1px solid #e2e8f0; margin: 24px 0;">
            <p style="font-size: 12px; color: #94a3b8; margin-bottom: 0;">
                If you did not request a password reset, you can safely ignore this email. Your password will remain unchanged.
            </p>
HTML;

        $plain = "Hello {$recipientName},\n\n"
            . "We received a request to reset the password for {$toEmail}.\n"
            . "Open the link below within 60 minutes to choose a new password:\n"
            . "{$resetLink}\n\n"
            . "If you did not request this, you can safely ignore this email.\n";

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout('Password Reset Request', $body), $plain);
    }

    /**
     * Send a Password Changed security confirmation email.
     */
    public static function sendPasswordChangedNotice($toEmail, $recipientName) {
        $appName = APP_NAME;
        $subject = "Your Password Was Changed - {$appName}";
        $safeName = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $when = date('F d, Y g:i A T');

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Hello, {$safeName}!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                This is a confirmation that the password for your <strong>{$appName}</strong> account was successfully updated on <strong>{$when}</strong>.
            </p>
            <p style="font-size: 14px; line-height: 1.6; color: #475569;">
                For your protection, all previous active sessions and Remember Me tokens have been signed out automatically.
            </p>
            <p style="font-size: 12px; color: #94a3b8; margin-bottom: 0;">
                If you did not make this change, please contact your system administrator immediately.
            </p>
HTML;

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout('Security Confirmation', $body));
    }

    /**
     * Send booking confirmation (to customer) or new booking alert (to shop owner).
     */
    public static function sendBookingConfirmation($toEmail, $recipientName, array $booking, string $trackUrl, bool $isShopOwner = false) {
        $code = (string) ($booking['booking_code'] ?? '');
        $subject = $isShopOwner
            ? "New Service Booking Received ({$code}) - " . APP_NAME
            : "Booking Confirmation ({$code}) - " . APP_NAME;

        $safeName    = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $safeCode    = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
        $safeService = htmlspecialchars((string) ($booking['service_type'] ?? ''), ENT_QUOTES, 'UTF-8');
        $safeVehicle = htmlspecialchars(trim(($booking['vehicle_make'] ?? '') . ' ' . ($booking['vehicle_model'] ?? '') . ' (' . ($booking['plate_number'] ?? '') . ')'), ENT_QUOTES, 'UTF-8');
        $safeSlot    = htmlspecialchars((string) ($booking['schedule_label'] ?? ($booking['preferred_date'] ?? '')), ENT_QUOTES, 'UTF-8');
        $safeUrl     = htmlspecialchars($trackUrl, ENT_QUOTES, 'UTF-8');
        $ctaLabel    = $isShopOwner ? 'Manage Booking' : 'Track Live Progress';
        $intro       = $isShopOwner
            ? "A customer has submitted a new advance service booking for your shop."
            : "Your advance service booking has been received! Use the link below to follow live shop progress.";

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Hello, {$safeName}!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">{$intro}</p>
            <table width="100%" cellpadding="8" cellspacing="0" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 14px; margin: 18px 0;">
                <tr><td style="color: #64748b;">Booking Code</td><td style="font-weight: 700; color: #0f172a;">{$safeCode}</td></tr>
                <tr><td style="color: #64748b;">Service</td><td style="color: #0f172a;">{$safeService}</td></tr>
                <tr><td style="color: #64748b;">Vehicle</td><td style="color: #0f172a;">{$safeVehicle}</td></tr>
                <tr><td style="color: #64748b;">Schedule</td><td style="color: #0f172a;">{$safeSlot}</td></tr>
            </table>
            <div style="text-align: center; margin: 26px 0;">
                <a href="{$safeUrl}" style="background: linear-gradient(135deg, #0ea5e9, #0284c7); color: #ffffff; padding: 12px 26px; text-decoration: none; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-block;">
                    {$ctaLabel}
                </a>
            </div>
HTML;

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout('Service Booking', $body));
    }

    /**
     * Send live milestone status update email to customer.
     */
    public static function sendBookingStatusUpdate($toEmail, $recipientName, array $booking, string $note, string $trackUrl) {
        $code     = (string) ($booking['booking_code'] ?? '');
        $status   = (string) ($booking['status'] ?? 'Updated');
        $progress = (int) ($booking['progress_percent'] ?? 0);
        $subject  = "Service Update: {$status} ({$code}) - " . APP_NAME;

        $safeName    = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $safeCode    = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
        $safeStatus  = htmlspecialchars($status, ENT_QUOTES, 'UTF-8');
        $safeService = htmlspecialchars((string) ($booking['service_type'] ?? ''), ENT_QUOTES, 'UTF-8');
        $safeNote    = nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8'));
        $safeUrl     = htmlspecialchars($trackUrl, ENT_QUOTES, 'UTF-8');

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Hello, {$safeName}!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                Your service booking <strong>{$safeCode}</strong> ({$safeService}) is now <strong>{$safeStatus} ({$progress}%)</strong>.
            </p>
            <div style="background: #f8fafc; border-left: 4px solid #0ea5e9; padding: 12px 16px; margin: 18px 0; font-size: 14px; color: #334155;">
                {$safeNote}
            </div>
            <div style="text-align: center; margin: 26px 0;">
                <a href="{$safeUrl}" style="background: linear-gradient(135deg, #0ea5e9, #0284c7); color: #ffffff; padding: 12px 26px; text-decoration: none; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-block;">
                    View Live Tracker
                </a>
            </div>
HTML;

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout('Live Service Progress', $body));
    }

    /**
     * Send Invoice Issued or Payment Receipt email (formatted in PHP Peso ₱).
     */
    public static function sendInvoiceOrPaymentReceipt($toEmail, $recipientName, array $receipt, string $trackUrl) {
        $refNo   = (string) ($receipt['reference_no'] ?? '');
        $isPay   = !empty($receipt['is_payment']);
        $subject = $isPay
            ? "Payment Receipt ({$refNo}) - " . APP_NAME
            : "Service Invoice Issued ({$refNo}) - " . APP_NAME;

        $safeName   = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $safeRef    = htmlspecialchars($refNo, ENT_QUOTES, 'UTF-8');
        $safeStatus = htmlspecialchars((string) ($receipt['payment_status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8');
        $safeMethod = htmlspecialchars((string) ($receipt['payment_method'] ?? 'Cash'), ENT_QUOTES, 'UTF-8');
        $totalFmt   = '₱' . number_format((float) ($receipt['amount'] ?? 0), 2);
        $paidFmt    = '₱' . number_format((float) ($receipt['paid_now'] ?? $receipt['amount_paid'] ?? 0), 2);
        $balFmt     = '₱' . number_format((float) ($receipt['balance'] ?? 0), 2);
        $safeUrl    = htmlspecialchars($trackUrl, ENT_QUOTES, 'UTF-8');
        $heading    = $isPay ? 'Payment Receipt' : 'Service Invoice';
        $intro      = $isPay
            ? "Thank you! We received your payment of <strong>{$paidFmt}</strong> via {$safeMethod}."
            : "A service invoice has been issued for your booking. You can view the summary below.";

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Hello, {$safeName}!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">{$intro}</p>
            <table width="100%" cellpadding="8" cellspacing="0" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 14px; margin: 18px 0;">
                <tr><td style="color: #64748b;">Reference No.</td><td style="font-weight: 700; color: #0f172a;">{$safeRef}</td></tr>
                <tr><td style="color: #64748b;">Total Amount</td><td style="color: #0f172a;">{$totalFmt}</td></tr>
                <tr><td style="color: #64748b;">Remaining Balance</td><td style="font-weight: 700; color: #0f172a;">{$balFmt}</td></tr>
                <tr><td style="color: #64748b;">Payment Status</td><td style="font-weight: 700; color: #0284c7;">{$safeStatus}</td></tr>
            </table>
            <div style="text-align: center; margin: 26px 0;">
                <a href="{$safeUrl}" style="background: linear-gradient(135deg, #10b981, #059669); color: #ffffff; padding: 12px 26px; text-decoration: none; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-block;">
                    View Booking &amp; Billing
                </a>
            </div>
HTML;

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout($heading, $body));
    }

    /**
     * Send an Admin diagnostic test email to verify Mailpit / SMTP connectivity.
     */
    public static function sendTestEmail($toEmail, $recipientName) {
        $subject = "Mailpit SMTP Test Email - " . APP_NAME;
        $safeName = htmlspecialchars((string) $recipientName, ENT_QUOTES, 'UTF-8');
        $hostPort = htmlspecialchars(SMTP_HOST . ':' . SMTP_PORT, ENT_QUOTES, 'UTF-8');
        $sentAt   = date('Y-m-d H:i:s T');

        $body = <<<HTML
            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px;">Mailpit Delivery Verified!</h3>
            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                Hello <strong>{$safeName}</strong>, this test email confirms that <strong>VMS Tracker</strong> is successfully sending emails through <code>{$hostPort}</code>.
            </p>
            <p style="font-size: 13px; color: #64748b; margin-bottom: 0;">Sent at: {$sentAt}</p>
HTML;

        return self::send($toEmail, $recipientName, $subject, self::wrapBrandedLayout('SMTP Diagnostic Test', $body));
    }

    /**
     * Wrap inner HTML fragment in the shared VMS branded email layout.
     */
    private static function wrapBrandedLayout(string $subtitle, string $innerHtml): string {
        $safeApp = htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8');
        $safeSub = htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{$safeSub}</title>
</head>
<body style="font-family: 'Inter', -apple-system, BlinkMacSystemFont, Arial, sans-serif; background-color: #f1f5f9; margin: 0; padding: 32px 15px;">
    <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.06);">
        <tr>
            <td style="background: linear-gradient(135deg, #0ea5e9, #0284c7); padding: 28px 24px; text-align: center; color: #ffffff;">
                <h2 style="margin: 0; font-size: 22px; font-weight: 700; letter-spacing: 0.4px;">{$safeApp}</h2>
                <p style="margin: 6px 0 0 0; opacity: 0.9; font-size: 13px;">{$safeSub}</p>
            </td>
        </tr>
        <tr>
            <td style="padding: 32px 28px; color: #334155;">
                {$innerHtml}
            </td>
        </tr>
        <tr>
            <td style="background-color: #f8fafc; padding: 14px 24px; text-align: center; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0;">
                &copy; {$safeApp}. All rights reserved.
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }

    /**
     * Native PHP RFC 5321 SMTP client supporting unauthenticated Mailpit and TLS/SSL authenticated relays.
     */
    private static function sendSmtp(
        array $smtp,
        string $to,
        string $toName,
        string $fromEmail,
        string $fromName,
        string $subject,
        string $htmlBody,
        string $plainText
    ): bool {
        $host       = (string) $smtp['host'];
        $port       = (int) $smtp['port'];
        $user       = (string) ($smtp['user'] ?? '');
        $pass       = (string) ($smtp['pass'] ?? '');
        $encryption = strtolower(trim((string) ($smtp['encryption'] ?? '')));

        $isLocal = ($host === '127.0.0.1' || $host === 'localhost' || $host === '::1');
        $timeout = $isLocal ? 3 : 10;
        $useSsl  = ($encryption === 'ssl' || $port === 465);

        $address = ($useSsl ? 'ssl://' : 'tcp://') . $host . ':' . $port;

        $socket = @stream_socket_client($address, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if (!$socket) {
            throw new \Exception("Could not connect to SMTP server {$host}:{$port} - {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, $timeout);
        self::expectResponse($socket, 220);

        $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', (string) (gethostname() ?: 'localhost')) ?: 'localhost';
        self::sendCommand($socket, "EHLO {$ehloHost}", 250);

        // Negotiate STARTTLS only when explicitly configured for TLS
        if ($encryption === 'tls' && !$useSsl) {
            self::sendCommand($socket, "STARTTLS", 220);
            $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$crypto) {
                @fclose($socket);
                throw new \Exception("STARTTLS negotiation failed");
            }
            self::sendCommand($socket, "EHLO {$ehloHost}", 250);
        }

        // Authenticate only when credentials are provided (Mailpit works without AUTH)
        if ($user !== '' && $pass !== '') {
            self::sendCommand($socket, "AUTH LOGIN", 334);
            self::sendCommand($socket, base64_encode($user), 334);
            self::sendCommand($socket, base64_encode($pass), 235);
        }

        self::sendCommand($socket, "MAIL FROM:<{$fromEmail}>", 250);
        self::sendCommand($socket, "RCPT TO:<{$to}>", 250);
        self::sendCommand($socket, "DATA", 354);

        $dateHeader = date('r');
        $msgId      = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';
        $boundary   = 'vms_alt_' . bin2hex(random_bytes(10));

        $headers  = "Date: {$dateHeader}\r\n";
        $headers .= "Message-ID: {$msgId}\r\n";
        $headers .= "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <{$fromEmail}>\r\n";
        $headers .= "To: =?UTF-8?B?" . base64_encode($toName ?: $to) . "?= <{$to}>\r\n";
        $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";

        $body  = "--{$boundary}\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($plainText)) . "\r\n";
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
        $body .= "--{$boundary}--\r\n";

        // RFC 5321 dot-stuffing safety
        $emailData = $headers . "\r\n" . preg_replace('/^\./m', '..', $body) . "\r\n.\r\n";

        @fwrite($socket, $emailData);
        self::expectResponse($socket, 250);

        self::sendCommand($socket, "QUIT", 221);
        @fclose($socket);

        return true;
    }

    private static function sanitizeHeaderValue(string $val): string {
        return trim(str_replace(["\r", "\n", "\0"], '', $val));
    }

    private static function sendCommand($socket, $cmd, $expectedCode) {
        @fwrite($socket, $cmd . "\r\n");
        return self::expectResponse($socket, $expectedCode);
    }

    private static function expectResponse($socket, $expectedCode) {
        $response = '';
        while ($line = @fgets($socket, 512)) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);
        if ($code !== (int) $expectedCode) {
            throw new \Exception("SMTP Error: Expected {$expectedCode}, received: " . trim($response));
        }

        return $response;
    }

    private static function logMail($message) {
        $logPath = __DIR__ . '/../logs/mail.log';
        $entry = "[" . date('Y-m-d H:i:s') . "] " . $message . PHP_EOL;
        @file_put_contents($logPath, $entry, FILE_APPEND);
    }
}
