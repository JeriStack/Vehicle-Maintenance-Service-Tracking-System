<?php
// tests/Unit/MailHelperTest.php
namespace Tests\Unit;

use Tests\TestCase;

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/mail.php';
require_once __DIR__ . '/../../helpers/mail_helper.php';

class MailHelperTest extends TestCase {

    public function testSendInLogMode() {
        // MailHelper in fallback/log mode should succeed and log
        $res = \MailHelper::send('user@example.com', 'Test User', 'Test Subject', '<p>Hello</p>');
        $this->assertTrue($res['success']);
        $this->assertArrayHasKey('mode', $res);
        $this->assertArrayHasKey('message', $res);
    }

    public function testSendPasswordResetStructure() {
        $resetLink = 'http://localhost/Vehicle-Maintenance-Service-Tracking-System/auth/reset_password.php?token=test_token_123&email=user%40example.com';
        $res = \MailHelper::sendPasswordReset('user@example.com', 'John Owner', $resetLink);
        
        $this->assertTrue($res['success']);
    }

    public function testMailConstantsDefined() {
        $this->assertTrue(defined('MAIL_DRIVER'));
        $this->assertTrue(defined('SMTP_HOST'));
        $this->assertTrue(defined('SMTP_PORT'));
        $this->assertTrue(defined('MAIL_FROM_ADDRESS'));
        $this->assertTrue(defined('MAIL_FROM_NAME'));
        $this->assertTrue(defined('MAILPIT_UI_URL'));
    }

    public function testCheckSmtpConnectionReportsUnreachableGracefully() {
        $res = \MailHelper::checkSmtpConnection(0.2, ['host' => '127.0.0.1', 'port' => 65432]);
        $this->assertFalse($res['reachable']);
        $this->assertSame('127.0.0.1', $res['host']);
        $this->assertSame(65432, $res['port']);
    }

    public function testBrandedWorkflowEmailTemplatesSucceed() {
        $changed = \MailHelper::sendPasswordChangedNotice('customer@example.com', 'Demo Customer');
        $this->assertTrue($changed['success']);

        $booking = \MailHelper::sendBookingConfirmation('customer@example.com', 'Demo Customer', [
            'booking_code'   => 'BK-20261204-TEST',
            'service_type'   => 'Oil & Filter Change',
            'vehicle_make'   => 'Toyota',
            'vehicle_model'  => 'Vios',
            'plate_number'   => 'ABC-1234',
            'schedule_label' => 'Dec 05, 2026 at 10:00 AM',
        ], 'http://localhost/customer/track.php?id=1', false);
        $this->assertTrue($booking['success']);

        $receipt = \MailHelper::sendInvoiceOrPaymentReceipt('customer@example.com', 'Demo Customer', [
            'reference_no'   => 'TXN-20261204-TEST',
            'amount'         => 2500.00,
            'paid_now'       => 1000.00,
            'balance'        => 1500.00,
            'payment_method' => 'GCash',
            'payment_status' => 'Partial',
            'is_payment'     => true,
        ], 'http://localhost/customer/track.php?id=1');
        $this->assertTrue($receipt['success']);
    }
}

