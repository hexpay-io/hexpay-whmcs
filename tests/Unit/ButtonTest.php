<?php

namespace HexPay\Whmcs\Tests\Unit;

use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Lang;
use HexPay\Whmcs\View\Button;
use PHPUnit\Framework\TestCase;

final class ButtonTest extends TestCase
{
    public function testAutoThemeShipsContrastScript(): void
    {
        $html = Button::form('https://billing.example.com/x', 7, 'tok', 'auto', new Lang('english'));
        $this->assertStringContainsString('hexpay-btn--auto', $html);
        $this->assertStringContainsString('data-hexpay-scheme', $html);
    }

    public function testForcedThemesHaveNoScript(): void
    {
        foreach (['dark', 'light'] as $theme) {
            $html = Button::form('https://billing.example.com/x', 7, 'tok', $theme, new Lang('english'));
            $this->assertStringContainsString('hexpay-btn--' . $theme, $html);
            $this->assertStringNotContainsString('<script', $html, $theme);
        }
    }

    public function testUnknownThemeFallsBackToAuto(): void
    {
        $this->assertSame('auto', Settings::fromParams(['buttonTheme' => 'neon'])->buttonTheme);
    }

    public function testCssUsesOnlyPrefixedClassesAndNoOsMediaQuery(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/modules/gateways/hexpay/assets/button.css');
        $this->assertStringNotContainsString('prefers-color-scheme', $css, 'Auto follows the page, not the OS');
        preg_match_all('/\.([a-zA-Z][\w-]*)/', preg_replace('#/\*.*?\*/#s', '', $css), $m);
        $foreign = array_diff(array_unique($m[1]), ['dark', 'dark-mode', 'theme-dark', 'lagom-dark-mode']);
        foreach ($foreign as $class) {
            $this->assertStringStartsWith('hexpay-', $class);
        }
    }
}
