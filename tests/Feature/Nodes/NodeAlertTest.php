<?php

namespace Tests\Feature\Nodes;

use App\Ext\Nodes\NodeAlertService;
use App\Jobs\SendTelegramJob;
use App\Models\ExtNodeState;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

class NodeAlertTest extends DatabaseTestCase
{
    use NodeFixtures;

    private $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        config([
            'v2board.node_alert_enable' => 1,
            'v2board.node_alert_offline_seconds' => 600,
            'v2board.node_alert_quiet_minutes' => 30,
            'v2board.telegram_bot_enable' => 1,
            'v2board.telegram_bot_token' => 'TEST_TOKEN',
            'v2board.node_alert_telegram_chat_id' => '-1001234567890',
        ]);
        $this->createAdmin(['telegram_id' => 424242]);
        $this->events = [];
        foreach (['ext.node.offline', 'ext.node.recovered'] as $name) {
            Event::listen($name, function ($payload) use ($name) {
                $this->events[] = [$name, $payload];
            });
        }
    }

    private function run_(int $now): array
    {
        return (new NodeAlertService())->run($now);
    }

    private function telegramJobs(): int
    {
        return Bus::dispatched(SendTelegramJob::class)->count();
    }

    private function chatMessages(): array
    {
        return Http::recorded()->map(function ($pair) {
            return $pair[0]['text'];
        })->all();
    }

    public function testOfflineIsNotifiedOnceAndRecoveryOnce()
    {
        $node = $this->makeNode('vless', ['name' => 'HK 01']);
        $now = time();
        $this->heartbeat('vless', $node->id, $now - 60);
        $summary = $this->run_($now);
        $this->assertSame([], $summary['offline']);
        $this->assertSame(ExtNodeState::STATUS_ONLINE, ExtNodeState::first()->status);

        // goes silent
        $this->heartbeat('vless', $node->id, $now - 60);
        $summary = $this->run_($now + 700);
        $this->assertSame(['vless:' . $node->id], $summary['offline']);
        $this->assertSame(1, $this->telegramJobs());
        $this->assertCount(1, $this->chatMessages());
        $this->assertStringContainsString('节点掉线', $this->chatMessages()[0]);
        $this->assertStringContainsString('HK 01', $this->chatMessages()[0]);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.telegram.org/botTEST_TOKEN/sendMessage'
                && $request['chat_id'] === '-1001234567890';
        });

        // still offline, cache keys expired: no repeat
        $this->heartbeat('vless', $node->id, null);
        $summary = $this->run_($now + 4000);
        $this->assertSame([], $summary['offline']);
        $this->assertSame(1, $this->telegramJobs());
        $this->assertSame(ExtNodeState::STATUS_OFFLINE, ExtNodeState::first()->status);

        // back
        $this->heartbeat('vless', $node->id, $now + 4050);
        $summary = $this->run_($now + 4060);
        $this->assertSame(['vless:' . $node->id], $summary['recovered']);
        $this->assertSame(2, $this->telegramJobs());
        $this->assertStringContainsString('节点恢复', $this->chatMessages()[1]);
        $this->run_($now + 4120);
        $this->assertSame(2, $this->telegramJobs());

        $this->assertSame(['ext.node.offline', 'ext.node.recovered'], array_column($this->events, 0));
        $payload = $this->events[0][1];
        $this->assertSame((int)$node->id, $payload['server_id']);
        $this->assertSame('vless', $payload['type']);
        $this->assertSame('HK 01', $payload['name']);
        $this->assertSame($now - 60, $payload['last_check_at']);
        $this->assertTrue($payload['notified']);
    }

    public function testThresholdIsConfigurable()
    {
        config(['v2board.node_alert_offline_seconds' => 3600]);
        $node = $this->makeNode('trojan');
        $now = time();
        $this->heartbeat('trojan', $node->id, $now - 1800);
        $this->assertSame([], $this->run_($now)['offline']);
        $this->assertSame(['trojan:' . $node->id], $this->run_($now + 1801)['offline']);
    }

    public function testPushBasisUsesLastPush()
    {
        config(['v2board.node_alert_basis' => 'push']);
        $node = $this->makeNode('vmess');
        $now = time();
        $this->heartbeat('vmess', $node->id, $now, $now - 900);
        $this->assertSame(['vmess:' . $node->id], $this->run_($now)['offline']);

        config(['v2board.node_alert_basis' => 'any']);
        $other = $this->makeNode('vmess');
        $this->heartbeat('vmess', $other->id, $now, $now - 900);
        $this->assertSame([], $this->run_($now)['offline']);
    }

    public function testQuietPeriodSuppressesFlapping()
    {
        $node = $this->makeNode('vless');
        $t = time();
        $this->heartbeat('vless', $node->id, $t);
        $this->run_($t);
        $this->run_($t + 700);                      // offline -> notified
        $this->heartbeat('vless', $node->id, $t + 800);
        $this->run_($t + 800);                      // recovered -> notified
        $this->assertSame(2, $this->telegramJobs());

        $this->run_($t + 800 + 700);                // offline again 25 min after the first alert: quiet
        $this->assertSame(2, $this->telegramJobs());
        $state = ExtNodeState::first();
        $this->assertSame(ExtNodeState::STATUS_OFFLINE, $state->status);
        $this->assertSame(0, $state->offline_notified);
        $this->heartbeat('vless', $node->id, $t + 1600);
        $this->run_($t + 1600);                     // recovery of an un-notified outage is not sent
        $this->assertSame(2, $this->telegramJobs());
        $this->assertSame(['ext.node.offline', 'ext.node.recovered', 'ext.node.offline', 'ext.node.recovered'], array_column($this->events, 0));
        $this->assertFalse($this->events[2][1]['notified']);

        $this->run_($t + 1600 + 1900);              // > 30 min after the last alert: notified again
        $this->assertSame(3, $this->telegramJobs());
    }

    public function testMutedNodeIsNotNotifiedButStateAndEventsContinue()
    {
        $node = $this->makeNode('hysteria');
        ExtNodeState::create(['server_type' => 'hysteria', 'server_id' => $node->id, 'status' => 1, 'muted' => 1]);
        $t = time();
        $this->heartbeat('hysteria', $node->id, $t - 1000);
        $this->assertSame(['hysteria:' . $node->id], $this->run_($t)['offline']);
        $this->assertSame(0, $this->telegramJobs());
        Http::assertNothingSent();
        $this->assertTrue($this->events[0][1]['muted']);
        $this->assertFalse($this->events[0][1]['notified']);
    }

    public function testMuteExpires()
    {
        $node = $this->makeNode('tuic');
        $t = time();
        ExtNodeState::create(['server_type' => 'tuic', 'server_id' => $node->id, 'status' => 1, 'muted' => 1, 'mute_until' => $t - 1]);
        $this->heartbeat('tuic', $node->id, $t - 1000);
        $this->run_($t);
        $this->assertSame(1, $this->telegramJobs());
    }

    public function testNeverSeenAndChildNodesAreIgnored()
    {
        $parent = $this->makeNode('vless');
        $this->makeNode('vless', ['parent_id' => $parent->id]);
        $this->makeNode('anytls'); // never connected
        $t = time();
        $this->heartbeat('vless', $parent->id, $t);
        $summary = $this->run_($t);
        $this->assertSame(2, $summary['checked']);
        $this->run_($t + 1000);
        $this->assertSame(1, $this->telegramJobs());
        $this->assertSame(2, ExtNodeState::count());
    }

    public function testRecoveryNotificationCanBeTurnedOff()
    {
        config(['v2board.node_alert_notify_recovery' => 0]);
        $node = $this->makeNode('v2node');
        $t = time();
        $this->heartbeat('v2node', $node->id, $t - 1000);
        $this->run_($t);
        $this->heartbeat('v2node', $node->id, $t + 10);
        $this->assertSame(['v2node:' . $node->id], $this->run_($t + 20)['recovered']);
        $this->assertSame(1, $this->telegramJobs());
    }

    public function testChatOnlyWhenAdminsDisabled()
    {
        config(['v2board.node_alert_notify_admins' => 0]);
        $node = $this->makeNode('shadowsocks');
        $this->heartbeat('shadowsocks', $node->id, time() - 1000);
        $this->run_(time());
        $this->assertSame(0, $this->telegramJobs());
        $this->assertCount(1, $this->chatMessages());
    }

    public function testNoChatWithoutChatId()
    {
        config(['v2board.node_alert_telegram_chat_id' => null]);
        $node = $this->makeNode('shadowsocks');
        $this->heartbeat('shadowsocks', $node->id, time() - 1000);
        $this->run_(time());
        $this->assertSame(1, $this->telegramJobs());
        Http::assertNothingSent();
    }

    public function testChatFailureDoesNotBreakTheCheck()
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'], 400)]);
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time() - 1000);
        $this->assertSame(['vless:' . $node->id], $this->run_(time())['offline']);
        $this->assertSame(ExtNodeState::STATUS_OFFLINE, ExtNodeState::first()->status);
    }

    public function testStateOfDeletedNodesIsRemoved()
    {
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time());
        $this->run_(time());
        $this->assertSame(1, ExtNodeState::count());
        $node->delete();
        $this->run_(time());
        $this->assertSame(0, ExtNodeState::count());
    }

    public function testConcurrentRunIsSkipped()
    {
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time() - 5000);
        $lock = \Illuminate\Support\Facades\Cache::lock('EXT_NODE_ALERT_RUN', 120);
        $this->assertTrue($lock->get());
        $summary = $this->run_(time());
        $this->assertTrue($summary['skipped']);
        $this->assertSame(0, $this->telegramJobs());
        $lock->release();
        $this->assertSame(['vless:' . $node->id], $this->run_(time())['offline']);
    }

    public function testDisabledDoesNothing()
    {
        config(['v2board.node_alert_enable' => 0]);
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time() - 5000);
        $this->artisan('nodes:check')->assertExitCode(0);
        $this->assertSame(0, ExtNodeState::count());
        $this->assertSame(0, $this->telegramJobs());
    }

    public function testCommandsRunTheCheck()
    {
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time() - 5000);
        $this->artisan('nodes:check')->assertExitCode(0);
        $this->assertSame(1, $this->telegramJobs());
        $this->artisan('check:server')->assertExitCode(0); // delegates, already notified
        $this->assertSame(1, $this->telegramJobs());
    }

    public function testLegacyCheckServerWhenDisabled()
    {
        config(['v2board.node_alert_enable' => 0]);
        $node = $this->makeNode('vless');
        $this->heartbeat('vless', $node->id, time() - 2000);
        $this->artisan('check:server')->assertExitCode(0);
        $this->assertSame(1, $this->telegramJobs()); // legacy: 30 min threshold, admins only
        Http::assertNothingSent();
        $this->assertSame(0, ExtNodeState::count());
    }
}
