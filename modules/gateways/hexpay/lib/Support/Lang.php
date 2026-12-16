<?php

namespace HexPay\Whmcs\Support;

/** Client-facing strings from hexpay/lang/<language>.php, falling back to English. */
final class Lang
{
    /** @var array<string,string> */
    private array $strings;

    public function __construct(string $language, ?string $dir = null)
    {
        $dir ??= dirname(__DIR__, 2) . '/lang';
        $strings = self::load($dir . '/english.php');
        $language = strtolower(preg_replace('/[^a-z_-]/i', '', $language));
        if ($language !== '' && $language !== 'english') {
            $strings = self::load($dir . '/' . $language . '.php') + $strings;
        }
        $this->strings = $strings;
    }

    public function get(string $key): string
    {
        return $this->strings[$key] ?? $key;
    }

    /** @return array<string,string> */
    private static function load(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = include $file;
        return is_array($data) ? $data : [];
    }
}
