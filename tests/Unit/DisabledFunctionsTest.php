<?php

namespace HexPay\Whmcs\Tests\Unit;

use HexPay\Whmcs\Support\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * Shared hosting lists functions in php.ini `disable_functions`; since PHP 8 calling
 * one is a fatal Error. `disable_functions` cannot be changed at runtime, so the
 * real check runs a child PHP process started with a typical hoster blacklist.
 */
final class DisabledFunctionsTest extends TestCase
{
    private const DISABLED = 'set_time_limit,gethostbynamel,gethostbyname,getallheaders,curl_exec,'
        . 'exec,shell_exec,system,passthru,proc_open,popen,ini_set,putenv';

    public function testFunctionsAvailableByDefault(): void
    {
        $this->assertTrue(Runtime::available('strlen'));
        $this->assertFalse(Runtime::available('hexpay_no_such_function'));
    }

    public function testModuleSurvivesHosterDisableFunctions(): void
    {
        $root = dirname(__DIR__, 2);
        $script = <<<'PHP'
            <?php
            require $argv[1] . '/modules/gateways/hexpay/bootstrap.php';
            use HexPay\Whmcs\Support\Runtime;
            use HexPay\Whmcs\Admin\ConfigValidator;
            use HexPay\Whmcs\Http\CurlHttpClient;
            use HexPay\Whmcs\Http\TransportException;
            use HexPay\Whmcs\Webhook\WebhookHandler;

            $out = [];
            $out['set_time_limit'] = Runtime::available('set_time_limit');
            Runtime::extendTimeLimit(25);
            $out['extend_ok'] = true;
            $out['resolve'] = Runtime::resolveHost('example.com');
            $out['curl_usable'] = Runtime::curlUsable();
            $out['system_url'] = (new ConfigValidator(new CurlHttpClient()))->validateSystemUrl('https://billing.example.com/');
            try {
                (new CurlHttpClient())->request('GET', 'https://api.hexpay.io/v1/webhook/keys');
                $out['curl_request'] = 'no exception';
            } catch (TransportException $e) {
                $out['curl_request'] = 'transport_exception';
            }
            $_SERVER['HTTP_X_SIGNATURE'] = 'sig';
            $_SERVER['HTTP_X_SIGNATURE_KID'] = 'kid';
            $out['headers'] = WebhookHandler::requestHeaders();
            echo json_encode($out);
            PHP;

        $file = tempnam(sys_get_temp_dir(), 'hexpay');
        file_put_contents($file, $script);
        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('disable_functions=' . self::DISABLED)
                . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1';
            exec($cmd, $lines, $code);
        } finally {
            unlink($file);
        }
        $output = implode("\n", $lines);

        $this->assertSame(0, $code, $output);
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);
        $this->assertFalse($result['set_time_limit']);
        $this->assertTrue($result['extend_ok']);
        $this->assertSame([], $result['resolve']);
        $this->assertFalse($result['curl_usable']);
        $this->assertSame([], $result['system_url'], 'DNS check is skipped, not failed, when DNS functions are disabled');
        $this->assertSame('transport_exception', $result['curl_request']);
        $this->assertSame('sig', $result['headers']['x-signature']);
        $this->assertSame('kid', $result['headers']['x-signature-kid']);
    }
}
