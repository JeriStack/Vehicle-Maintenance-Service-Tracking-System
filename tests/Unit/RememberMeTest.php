<?php
// tests/Unit/RememberMeTest.php
namespace Tests\Unit;

use Tests\TestCase;
use VMS\Security\RememberMeService;

class RememberMeTest extends TestCase {

    public function testTokenFormatAndEntropy() {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        // 16 bytes = 32 hex chars
        $this->assertEquals(32, strlen($selector));
        // 32 bytes = 64 hex chars
        $this->assertEquals(64, strlen($validator));

        $cookieValue = $selector . ':' . $validator;
        $parts = explode(':', $cookieValue);

        $this->assertCount(2, $parts);
        $this->assertEquals($selector, $parts[0]);
        $this->assertEquals($validator, $parts[1]);
    }

    public function testHashEqualsValidation() {
        $validator = bin2hex(random_bytes(32));
        $hashedValidator = hash('sha256', $validator);

        // Valid validator must match
        $incomingHashed = hash('sha256', $validator);
        $this->assertTrue(hash_equals($hashedValidator, $incomingHashed));

        // Tampered validator must fail
        $tamperedValidator = bin2hex(random_bytes(32));
        $tamperedHashed = hash('sha256', $tamperedValidator);
        $this->assertFalse(hash_equals($hashedValidator, $tamperedHashed));
    }

    public function testTokenExpirationCalculation() {
        $futureExpires = date('Y-m-d H:i:s', time() + (86400 * 30));
        $this->assertTrue(strtotime($futureExpires) > time());

        $pastExpires = date('Y-m-d H:i:s', time() - 3600);
        $this->assertTrue(strtotime($pastExpires) < time());
    }

    public function testParseCookieValidatesExactHexFormat() {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        $parsed = RememberMeService::parseCookie($selector . ':' . $validator);
        $this->assertNotNull($parsed);
        $this->assertSame($selector, $parsed['selector']);
        $this->assertSame($validator, $parsed['validator']);

        // Reject malformed, short, non-hex, or multi-colon cookies
        $this->assertNull(RememberMeService::parseCookie(null));
        $this->assertNull(RememberMeService::parseCookie(''));
        $this->assertNull(RememberMeService::parseCookie('not-a-valid-token'));
        $this->assertNull(RememberMeService::parseCookie('short:token'));
        $this->assertNull(RememberMeService::parseCookie($selector . ':' . $validator . ':extra'));
    }

    public function testRememberedEmailValidationAndRetrieval() {
        $savedCookie = $_COOKIE[RememberMeService::EMAIL_COOKIE_NAME] ?? null;

        $_COOKIE[RememberMeService::EMAIL_COOKIE_NAME] = '  Demo@Example.COM  ';
        $this->assertSame('demo@example.com', RememberMeService::getRememberedEmail());

        $_COOKIE[RememberMeService::EMAIL_COOKIE_NAME] = 'not-an-email<script>';
        $this->assertSame('', RememberMeService::getRememberedEmail());

        if ($savedCookie === null) {
            unset($_COOKIE[RememberMeService::EMAIL_COOKIE_NAME]);
        } else {
            $_COOKIE[RememberMeService::EMAIL_COOKIE_NAME] = $savedCookie;
        }
    }
}

