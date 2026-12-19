<?php

namespace Tests\Feature\Account;

use App\Models\ServerVmess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class OnlineDevicesTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.rate_limit_enable' => 0, 'v2board.server_token' => 'test-node-token']);
    }

    private function vmessNode(string $name): int
    {
        return DB::table('v2_server_vmess')->insertGetId([
            'group_id' => json_encode(['1']), 'name' => $name, 'host' => 'example.com', 'port' => '443',
            'server_port' => 443, 'tls' => 0, 'show' => 1, 'rate' => '1', 'network' => 'tcp',
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function testListsIpsReportedByNodes()
    {
        $user = $this->createUser(['device_limit' => 2]);
        $nodeId = $this->vmessNode('Tokyo 01');
        // report through the real node endpoint
        $this->postJson('/api/v1/server/UniProxy/alive?token=test-node-token&node_type=vmess&node_id=' . $nodeId, [
            (string)$user->id => ['203.0.113.7', '2001:db8::1_' . $nodeId],
        ])->assertOk();
        // a stale/foreign entry with junk is ignored
        $cached = Cache::get('ALIVE_IP_USER_' . $user->id);
        $cached['weird'] = ['aliveips' => ['not-an-ip', '<script>'], 'lastupdateAt' => time()];
        Cache::put('ALIVE_IP_USER_' . $user->id, $cached, 120);

        $data = $this->getJson('/api/v1/user/ext/account/devices', $this->asUser($user))->assertOk()->json('data');
        $this->assertSame(2, $data['alive_ip']);
        $this->assertSame(2, $data['distinct_ip']);
        $this->assertSame(2, $data['device_limit']);
        $ips = array_column($data['devices'], 'ip');
        sort($ips);
        $this->assertSame(['2001:db8::1', '203.0.113.7'], $ips);
        $this->assertSame('Tokyo 01', $data['devices'][0]['node_name']);
        $this->assertSame('vmess', $data['devices'][0]['node_type']);
        $this->assertEqualsWithDelta(time(), $data['devices'][0]['last_seen_at'], 5);

        // other users see only their own
        $other = $this->getJson('/api/v1/user/ext/account/devices', $this->asUser($this->createUser()))->json('data');
        $this->assertSame([], $other['devices']);
    }

    public function testLogoutAllResetsUuidButKeepsSubscriptionToken()
    {
        $user = $this->createUser();
        Cache::put('ALIVE_IP_USER_' . $user->id, ['vmess1' => ['aliveips' => ['203.0.113.9'], 'lastupdateAt' => time()], 'alive_ip' => 1], 120);
        $headers = $this->asUser($user);
        $this->postJson('/api/v1/user/ext/account/devices/logout', [], $headers)->assertStatus(422); // needs confirm
        $res = $this->postJson('/api/v1/user/ext/account/devices/logout', ['confirm' => 1], $headers)->assertOk()->json('data');
        $this->assertArrayNotHasKey('subscribe_url', $res);
        $fresh = $user->fresh();
        $this->assertNotSame($user->uuid, $fresh->uuid);
        $this->assertSame($user->token, $fresh->token);
        $this->assertNull(Cache::get('ALIVE_IP_USER_' . $user->id));
        // the panel login session survives
        $this->getJson('/api/v1/user/info', $headers)->assertOk();
        // throttled
        $this->postJson('/api/v1/user/ext/account/devices/logout', ['confirm' => 1], $headers)->assertStatus(429);
    }

    public function testSettingsDisableEndpoints()
    {
        config(['v2board.account_devices_enable' => 0, 'v2board.account_devices_logout_enable' => 0]);
        $user = $this->createUser();
        $headers = $this->asUser($user);
        $this->getJson('/api/v1/user/ext/account/devices', $headers)->assertStatus(403);
        $this->postJson('/api/v1/user/ext/account/devices/logout', ['confirm' => 1], $headers)->assertStatus(403);
        $this->assertSame($user->uuid, $user->fresh()->uuid);
    }
}
