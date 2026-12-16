<?php

namespace HexPay\Whmcs\Tests\Unit;

use HexPay\Whmcs\Admin\TokenNotice;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Support\Jwt;
use HexPay\Whmcs\Tests\Support\TestCase as Base;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    public function testJwtClaims(): void
    {
        $token = Base::makeToken('store-uuid', 1900000000, 'My Store');
        $this->assertSame('store-uuid', Jwt::subject($token));
        $this->assertSame(1900000000, Jwt::expiresAt($token));
        $this->assertNull(Jwt::claims('not-a-jwt'));
    }

    public function testMaskKeepsLastFourCharacters(): void
    {
        $this->assertSame('****wxyz', Jwt::mask('abcdefghwxyz'));
    }

    public function testCheckoutUrlMustBeOnEnvironmentDomain(): void
    {
        $prod = Environment::fromName('production');
        $demo = Environment::fromName('demo');

        $this->assertTrue($prod->isCheckoutUrl('https://payment.hexpay.io/019327c6-2058-7901-b234-56789abcdeff'));
        $this->assertFalse($prod->isCheckoutUrl('http://payment.hexpay.io/x'));
        $this->assertFalse($prod->isCheckoutUrl('https://payment.hexpay.io.evil.com/x'));
        $this->assertFalse($prod->isCheckoutUrl('https://evil.com/payment.hexpay.io'));
        $this->assertFalse($prod->isCheckoutUrl('https://user@payment.hexpay.io/x'));
        $this->assertFalse($prod->isCheckoutUrl('https://demo.hexpay.io/x'));
        $this->assertTrue($demo->isCheckoutUrl('https://demo.hexpay.io/x'));
        $this->assertTrue($demo->isCheckoutUrl('https://demo.stage.hexpay.io/x'));
        $this->assertFalse($demo->isCheckoutUrl('https://payment.hexpay.io/x'));

        $stage = Environment::fromName('stage');
        $this->assertTrue($stage->isCheckoutUrl('https://payment.stage.hexpay.io/x'));
        $this->assertFalse($stage->isCheckoutUrl('https://payment.hexpay.io/x'));
        $this->assertFalse($prod->isCheckoutUrl('https://payment.stage.hexpay.io/x'));
    }

    public function testTokenNoticeWithin30Days(): void
    {
        $now = 1_800_000_000;
        $this->assertNull(TokenNotice::message(Base::makeToken('s', $now + 60 * 86400), $now));
        $this->assertStringContainsString('in 10 days', (string) TokenNotice::message(Base::makeToken('s', $now + 10 * 86400 + 5), $now));
        $this->assertStringContainsString('expired', (string) TokenNotice::message(Base::makeToken('s', $now - 1), $now));
    }
}
