<?php

namespace Tests\Feature\Notify;

use App\Ext\Webhook\UrlGuard;
use App\Models\WebhookEndpoint;
use Tests\DatabaseTestCase;

abstract class WebhookTestCase extends DatabaseTestCase
{
    const SECRET = 'test-secret-0123456789';

    /** fake DNS (no real lookups in tests) */
    protected $dns = [
        'hooks.example.com' => ['93.184.216.34'],
        'other.example.com' => ['93.184.216.35'],
        'internal.example.com' => ['10.1.2.3'],
        'localhost' => ['127.0.0.1'],
        'mixed.example.com' => ['93.184.216.34', '192.168.1.5'],
        'v6.example.com' => ['2606:2800:220:1:248:1893:25c8:1946'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        UrlGuard::$resolver = function ($host) {
            return $this->dns[$host] ?? [];
        };
        config(['v2board.rate_limit_enable' => 0]);
    }

    protected function tearDown(): void
    {
        UrlGuard::$resolver = null;
        parent::tearDown();
    }

    protected function endpoint(array $attributes = []): WebhookEndpoint
    {
        return WebhookEndpoint::create(array_merge([
            'name' => 'test',
            'url' => 'https://hooks.example.com/v2board',
            'secret' => self::SECRET,
            'events' => ['*'],
            'enabled' => 1,
        ], $attributes));
    }

    protected function adminUrl(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }
}
