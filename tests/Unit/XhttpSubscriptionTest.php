<?php

namespace Tests\Unit;

use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\Stash;
use App\Utils\Helper;
use PHPUnit\Framework\TestCase;

class XhttpSubscriptionTest extends TestCase
{
    private function node(array $extra = []): array
    {
        return array_merge([
            'type' => 'v2node', 'protocol' => 'vless', 'name' => 'x', 'host' => 'cdn.example.com', 'port' => 443,
            'network' => 'xhttp', 'tls' => 1, 'flow' => null,
            'tls_settings' => ['server_name' => 'a.example.com'],
            'network_settings' => ['path' => '/p', 'host' => 'a.example.com', 'mode' => 'packet-up'],
        ], $extra);
    }

    private function names(string $flag): array
    {
        return array_column(Helper::dropUnsupportedXhttp([
            $this->node(['name' => 'x']),
            $this->node(['name' => 'vmess-x', 'type' => 'vmess']),
            $this->node(['name' => 'ws', 'network' => 'ws']),
            ['type' => 'hysteria', 'name' => 'hy'],
        ], $flag), 'name');
    }

    public function testOnlyClientsWithoutXhttpLoseTheNode()
    {
        $all = ['x', 'vmess-x', 'ws', 'hy'];
        $without = ['ws', 'hy'];
        $this->assertSame($without, $this->names('sing-box 1.13.0'));
        $this->assertSame($without, $this->names('SFI/1.12.0 (Build 1; sing-box 1.12.0)'));
        $this->assertSame($without, $this->names('Stash/3.4.1 Clash/1.9.0'));
        $this->assertSame(['x', 'ws', 'hy'], $this->names('Stash/5.1.2 Clash/1.11.0'));
        $this->assertSame($without, $this->names('HiddifyNext/2.0.5 (ios) like ClashMeta v2ray sing-box'));
        $this->assertSame(['x', 'ws', 'hy'], $this->names('HiddifyNext/4.0.0 (ios) like ClashMeta v2ray sing-box'));
        $this->assertSame(['x', 'ws', 'hy'], $this->names('HiddifyNextX/10.1.0 (ios) like ClashMeta v2ray sing-box'));
        $this->assertSame($all, $this->names('mihomo/1.19.23'));
        $this->assertSame($all, $this->names('Shadowrocket/2000'));
        $this->assertSame($all, $this->names(''));
    }

    public function testSingboxVlessCarriesXhttpTransport()
    {
        foreach ([Singbox::class, SingboxOld::class] as $class) {
            $build = new \ReflectionMethod($class, 'buildVless');
            $build->setAccessible(true);
            $client = new $class([], []);
            $out = $build->invoke($client, 'uuid', $this->node());
            $this->assertSame(
                ['type' => 'xhttp', 'mode' => 'packet-up', 'path' => '/p', 'host' => 'a.example.com'],
                $out['transport']
            );
            $this->assertSame(['h2'], $out['tls']['alpn']);

            // Frankfurt 1、Taipei 1：REALITY，且没有填 network_settings
            $out = $build->invoke($client, 'uuid', $this->node([
                'tls' => 2, 'network_settings' => null,
                'tls_settings' => ['server_name' => 'a.example.com', 'public_key' => 'k', 'short_id' => 's'],
            ]));
            $this->assertSame(['type' => 'xhttp', 'mode' => 'auto', 'path' => '/'], $out['transport']);
            $this->assertArrayNotHasKey('alpn', $out['tls']);
        }
    }

    public function testStashVlessCarriesXhttpOpts()
    {
        $out = Stash::buildVless('uuid', $this->node());
        $this->assertSame('xhttp', $out['network']);
        $this->assertSame(['mode' => 'packet-up', 'path' => '/p', 'host' => 'a.example.com'], $out['xhttp-opts']);
    }
}
