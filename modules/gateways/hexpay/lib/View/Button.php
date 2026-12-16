<?php

namespace HexPay\Whmcs\View;

use HexPay\Whmcs\Support\Lang;

/** Invoice-page markup: the "Pay with crypto" form and status messages. Assets are inlined. */
final class Button
{
    /** @param string $theme "dark" | "light" | "auto" */
    public static function form(string $actionUrl, int $invoiceId, string $csrfToken, string $theme, Lang $lang): string
    {
        return '<form class="hexpay-form" method="post" action="' . self::e($actionUrl) . '">'
            . '<input type="hidden" name="invoiceid" value="' . $invoiceId . '">'
            . '<input type="hidden" name="token" value="' . self::e($csrfToken) . '">'
            . '<button type="submit" class="hexpay-btn hexpay-btn--' . $theme . '">'
            . '<span class="hexpay-btn__logo" aria-hidden="true">' . self::asset('logo.svg') . '</span>'
            . '<span>' . self::e($lang->get('button')) . '</span>'
            . '</button>'
            . '</form>'
            . ($theme === 'auto' ? '<script>' . self::asset('button.js') . '</script>' : '');
    }

    /** @param string $kind "info" | "warning" */
    public static function notice(string $text, string $kind = 'info'): string
    {
        // Own classes only: theme classes (e.g. Bootstrap .alert) look different in every theme.
        return '<div class="hexpay-notice hexpay-notice--' . $kind . '" role="status">' . self::e($text) . '</div>';
    }

    /** Printed with every _link output (themes may render it more than once). */
    public static function styles(): string
    {
        return '<style>' . self::asset('button.css') . '</style>';
    }

    private static function asset(string $file): string
    {
        static $cache = [];
        return $cache[$file] ??= (string) file_get_contents(dirname(__DIR__, 2) . '/assets/' . $file);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
