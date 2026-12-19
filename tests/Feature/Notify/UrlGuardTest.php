<?php

namespace Tests\Feature\Notify;

use App\Ext\Webhook\UrlGuard;
use App\Ext\Webhook\WebhookException;

class UrlGuardTest extends WebhookTestCase
{
    private function blocked(string $url, bool $allowPrivate = false): bool
    {
        try {
            UrlGuard::check($url, $allowPrivate);
            return false;
        } catch (WebhookException $e) {
            return true;
        }
    }

    public function testPrivateAndSpecialAddressesAreBlocked()
    {
        foreach ([
            'http://127.0.0.1/', 'http://127.1.2.3:8080/x', 'http://10.0.0.1/', 'http://172.16.5.4/', 'http://192.168.1.1/',
            'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/', 'http://0.0.0.0/', 'http://224.0.0.1/',
            'http://[::1]/', 'http://[::]/', 'http://[fe80::1]/', 'http://[fd00::1]/', 'http://[::ffff:127.0.0.1]/',
            'http://[::ffff:10.0.0.1]/', 'http://[64:ff9b::a9fe:a9fe]/', 'http://[2002:7f00:1::]/',
            'http://localhost/', 'http://internal.example.com/', 'http://mixed.example.com/',
        ] as $url) {
            $this->assertTrue($this->blocked($url), $url);
        }
    }

    public function testPublicAddressesPass()
    {
        foreach (['https://hooks.example.com/a?b=c', 'http://93.184.216.34:8080/', 'https://[2606:4700::1111]/', 'https://v6.example.com/'] as $url) {
            $this->assertFalse($this->blocked($url), $url);
        }
        $target = UrlGuard::check('https://hooks.example.com:8443/x');
        $this->assertSame(['scheme' => 'https', 'host' => 'hooks.example.com', 'port' => 8443, 'ip' => '93.184.216.34', 'ip_literal' => false], $target);
    }

    public function testMalformedOrUnsupportedUrlsAreRejected()
    {
        foreach (['', 'not a url', 'ftp://hooks.example.com/', 'file:///etc/passwd', 'gopher://hooks.example.com/', 'https://user:pass@hooks.example.com/',
                     "https://hooks.example.com/\n", 'https://unknown.example.com/', '//hooks.example.com/x'] as $url) {
            $this->assertTrue($this->blocked($url, true), var_export($url, true));
        }
    }

    public function testAllowPrivateSettingPermitsInternalTargets()
    {
        $this->assertFalse($this->blocked('http://127.0.0.1:9000/hook', true));
        $this->assertFalse($this->blocked('http://internal.example.com/', true));
    }
}
