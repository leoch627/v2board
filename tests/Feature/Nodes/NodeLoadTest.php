<?php

namespace Tests\Feature\Nodes;

use App\Ext\Nodes\NodeAlertService;
use App\Ext\Nodes\NodeLoadService;
use App\Jobs\SendTelegramJob;
use App\Models\ExtNodeLoad;
use App\Models\ExtNodeState;
use App\Models\StatServer;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

class NodeLoadTest extends DatabaseTestCase
{
    use NodeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        config([
            'v2board.server_token' => 'node-token-123456',
            'v2board.telegram_bot_enable' => 1,
            'v2board.telegram_bot_token' => 'TEST_TOKEN',
            'v2board.node_load_alert_enable' => 1,
            'v2board.node_load_cpu_threshold' => 90,
            'v2board.node_load_mem_threshold' => 80,
            'v2board.node_load_alert_minutes' => 5,
            'v2board.node_load_sample_seconds' => 60,
            'v2board.node_alert_quiet_minutes' => 0,
        ]);
        $this->createAdmin(['telegram_id' => 515151]);
    }

    private function sample(string $type, int $id, int $at, float $cpu, int $memUsedPct = 10, int $diskUsedPct = 10): void
    {
        ExtNodeLoad::create([
            'server_type' => $type, 'server_id' => $id, 'cpu' => $cpu,
            'mem_total' => 1000, 'mem_used' => $memUsedPct * 10,
            'disk_total' => 1000, 'disk_used' => $diskUsedPct * 10,
            'recorded_at' => $at,
        ]);
    }

    private function statusUrl(string $type, int $id): string
    {
        return '/api/v1/server/UniProxy/status?token=node-token-123456&node_type=' . $type . '&node_id=' . $id;
    }

    public function testStatusReportIsCachedAndSampled()
    {
        $node = $this->makeNode('vless');
        $body = ['cpu' => 37.5, 'mem' => ['total' => 2048, 'used' => 1024], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 10000, 'used' => 2500]];
        $this->postJson($this->statusUrl('vless', $node->id), $body)->assertOk()->assertJson(['data' => true]);
        $current = NodeLoadService::current('vless', $node->id);
        $this->assertSame(37.5, $current['cpu']);
        $this->assertSame(50.0, $current['mem_percent']);
        $this->assertSame(25.0, $current['disk_percent']);
        $this->assertSame(1, ExtNodeLoad::count());

        // within the sample interval: cache updated, no new row
        $body['cpu'] = 50;
        $this->postJson($this->statusUrl('vless', $node->id), $body)->assertOk();
        $this->assertSame(1, ExtNodeLoad::count());
        $this->assertSame(50.0, NodeLoadService::current('vless', $node->id)['cpu']);
    }

    public function testStatusAcceptsV2rayAliasAndFlatKeys()
    {
        $node = $this->makeNode('vmess');
        $this->postJson($this->statusUrl('v2ray', $node->id), ['cpu' => 5, 'mem_total' => 100, 'mem_used' => 30])->assertOk();
        $row = ExtNodeLoad::first();
        $this->assertSame('vmess', $row->server_type);
        $this->assertSame(30, $row->mem_used);
    }

    public function testStatusValidationAndToken()
    {
        $node = $this->makeNode('vless');
        $this->postJson($this->statusUrl('vless', $node->id), ['cpu' => 150, 'mem' => ['total' => 1, 'used' => 1]])->assertStatus(422);
        $this->postJson('/api/v1/server/UniProxy/status?token=wrong&node_type=vless&node_id=' . $node->id, ['cpu' => 1, 'mem' => ['total' => 1, 'used' => 1]])->assertStatus(500);
        $this->assertSame(0, ExtNodeLoad::count());
    }

    public function testCpuOverThresholdForTheWholeWindowAlertsOnceAndRecovers()
    {
        $events = [];
        Event::listen('ext.node.load_alert', function ($p) use (&$events) { $events[] = ['alert', $p]; });
        Event::listen('ext.node.load_recovered', function ($p) use (&$events) { $events[] = ['recovered', $p]; });
        $node = $this->makeNode('trojan', ['name' => 'JP']);
        $now = time();
        for ($t = $now - 300; $t <= $now; $t += 60) {
            $this->sample('trojan', $node->id, $t, 95);
        }
        $summary = (new NodeAlertService())->run($now);
        $this->assertSame(['trojan:' . $node->id], $summary['load_alert']);
        $this->assertSame(1, Bus::dispatched(SendTelegramJob::class)->count());
        $state = ExtNodeState::first();
        $this->assertSame(1, $state->load_status);
        $this->assertStringContainsString('CPU 95%', $state->load_reason);

        $this->sample('trojan', $node->id, $now + 60, 97);
        $this->assertSame([], (new NodeAlertService())->run($now + 60)['load_alert']);
        $this->assertSame(1, Bus::dispatched(SendTelegramJob::class)->count());

        $this->sample('trojan', $node->id, $now + 120, 20);
        $this->assertSame(['trojan:' . $node->id], (new NodeAlertService())->run($now + 120)['load_recovered']);
        $this->assertSame(2, Bus::dispatched(SendTelegramJob::class)->count());
        $this->assertSame(['alert', 'recovered'], array_column($events, 0));
        $this->assertSame('JP', $events[0][1]['name']);
    }

    public function testShortSpikeDoesNotAlert()
    {
        $node = $this->makeNode('vless');
        $now = time();
        $this->sample('vless', $node->id, $now - 300, 50);
        for ($t = $now - 240; $t <= $now; $t += 60) {
            $this->sample('vless', $node->id, $t, 99);
        }
        // the sample at now-300 is inside the window and below the threshold
        $this->assertSame([], (new NodeAlertService())->run($now)['load_alert']);

        // too little history to cover the window
        $other = $this->makeNode('vless');
        $this->sample('vless', $other->id, $now - 60, 99);
        $this->sample('vless', $other->id, $now, 99);
        $this->assertSame([], (new NodeAlertService())->run($now)['load_alert']);
    }

    public function testMemoryThresholdAndPerNodeOverride()
    {
        config(['v2board.node_load_alert_minutes' => 0]);
        $a = $this->makeNode('vless');
        $b = $this->makeNode('vless');
        $now = time();
        $this->sample('vless', $a->id, $now, 10, 85);
        $this->sample('vless', $b->id, $now, 10, 85);
        ExtNodeState::create(['server_type' => 'vless', 'server_id' => $b->id, 'mem_threshold' => 95]);
        $summary = (new NodeAlertService())->run($now);
        $this->assertSame(['vless:' . $a->id], $summary['load_alert']);
    }

    public function testStaleDataIsIgnored()
    {
        config(['v2board.node_load_alert_minutes' => 0]);
        $node = $this->makeNode('vless');
        $now = time();
        $this->sample('vless', $node->id, $now - 3600, 99);
        $this->assertSame([], (new NodeAlertService())->run($now)['load_alert']);
    }

    public function testMutedLoadAlertIsNotSent()
    {
        config(['v2board.node_load_alert_minutes' => 0]);
        $node = $this->makeNode('vless');
        ExtNodeState::create(['server_type' => 'vless', 'server_id' => $node->id, 'muted' => 1]);
        $this->sample('vless', $node->id, time(), 99);
        $this->assertSame(['vless:' . $node->id], (new NodeAlertService())->run(time())['load_alert']);
        $this->assertSame(0, Bus::dispatched(SendTelegramJob::class)->count());
    }

    public function testAdminOverviewLoadAndTrafficEndpoints()
    {
        $admin = $this->createAdmin();
        $node = $this->makeNode('vless', ['name' => 'SG']);
        $child = $this->makeNode('vless', ['name' => 'SG-child', 'parent_id' => $node->id]);
        $now = time();
        $this->heartbeat('vless', $node->id, $now - 10, $now - 20);
        NodeLoadService::report('vless', $node->id, ['cpu' => 12, 'mem' => ['total' => 100, 'used' => 40]]);
        for ($i = 1; $i <= 5; $i++) {
            $this->sample('vless', $node->id, $now - $i * 600, 10 * $i);
        }
        StatServer::create(['server_id' => $node->id, 'server_type' => 'vless', 'u' => 100, 'd' => 200, 'record_type' => 'd', 'record_at' => strtotime(date('Y-m-d'))]);

        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/nodes/overview', $this->asUser($admin))->assertOk();
        $nodes = collect($res->json('data.nodes'))->keyBy('name');
        $this->assertTrue($nodes['SG']['online']);
        $this->assertSame(12, (int)$nodes['SG']['load']['cpu']);
        $this->assertSame((int)$node->id, $nodes['SG-child']['parent_id']);
        $this->assertTrue($nodes['SG-child']['online']);
        $this->assertArrayNotHasKey('install_command', $nodes['SG']);

        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/nodes/load?type=vless&id=' . $node->id . '&hours=2', $this->asUser($admin))->assertOk();
        $this->assertGreaterThanOrEqual(6, count($res->json('data.series')));
        $this->assertSame(80, $res->json('data.thresholds.mem'));

        // child: parent's data
        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/nodes/traffic?type=vless&id=' . $child->id, $this->asUser($admin))->assertOk();
        $this->assertSame(300, $res->json('data.0.u') + $res->json('data.0.d'));
    }

    public function testAdminMuteAndThresholdEndpoints()
    {
        $admin = $this->createAdmin();
        $node = $this->makeNode('tuic');
        $base = '/api/v1/' . $this->adminPath() . '/ext/nodes/';
        $this->postJson($base . 'mute', ['type' => 'tuic', 'id' => $node->id, 'muted' => 1, 'minutes' => 60], $this->asUser($admin))->assertOk();
        $state = ExtNodeState::first();
        $this->assertTrue($state->isMuted());
        $this->assertEqualsWithDelta(time() + 3600, $state->mute_until, 5);

        $this->postJson($base . 'thresholds', ['type' => 'tuic', 'id' => $node->id, 'cpu' => 70, 'mem' => ''], $this->asUser($admin))
            ->assertOk()->assertJson(['data' => ['cpu' => 70, 'mem' => 80]]);
        $this->postJson($base . 'thresholds', ['type' => 'tuic', 'id' => $node->id, 'cpu' => 101], $this->asUser($admin))->assertStatus(422);
        $this->postJson($base . 'mute', ['type' => 'tuic', 'id' => $node->id, 'muted' => 0], $this->asUser($admin))->assertOk();
        $this->assertFalse(ExtNodeState::first()->isMuted());

        $child = $this->makeNode('tuic', ['parent_id' => $node->id]);
        $this->postJson($base . 'mute', ['type' => 'tuic', 'id' => $child->id, 'muted' => 1], $this->asUser($admin))->assertStatus(500);
        $this->postJson($base . 'mute', ['type' => 'nope', 'id' => 1, 'muted' => 1], $this->asUser($admin))->assertStatus(500);
    }

    public function testNonAdminIsRejected()
    {
        $user = $this->createUser();
        $this->getJson('/api/v1/' . $this->adminPath() . '/ext/nodes/overview', $this->asUser($user))->assertStatus(403);
    }

    public function testCleanupDeletesOldSamples()
    {
        config(['v2board.node_load_retention_days' => 7]);
        $node = $this->makeNode('vless');
        $this->sample('vless', $node->id, time() - 8 * 86400, 1);
        $this->sample('vless', $node->id, time() - 86400, 1);
        $this->artisan('nodes:cleanup')->assertExitCode(0);
        $this->assertSame(1, ExtNodeLoad::count());
    }
}
