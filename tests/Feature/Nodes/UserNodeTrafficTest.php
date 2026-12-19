<?php

namespace Tests\Feature\Nodes;

use App\Ext\Nodes\RecordUserNodeTrafficJob;
use App\Ext\Nodes\UserNodeTraffic;
use App\Models\ExtStatUserNode;
use App\Services\UserService;
use Illuminate\Support\Facades\Bus;
use Tests\DatabaseTestCase;

class UserNodeTrafficTest extends DatabaseTestCase
{
    use NodeFixtures;

    private function day(string $date): int
    {
        return strtotime($date);
    }

    public function testRecordAddsUpPerUserNodeRateAndDay()
    {
        $today = strtotime(date('Y-m-d'));
        UserNodeTraffic::record([5 => [100, 200], 6 => [1, 1]], 'vless', 3, '1.5', $today);
        UserNodeTraffic::record([5 => [10, 20], 7 => [0, 0]], 'vless', 3, '1.5', $today);
        UserNodeTraffic::record([5 => [1000, 0]], 'vless', 3, '2', $today);
        UserNodeTraffic::record([5 => [7, 7]], 'trojan', 3, '1', $today);
        $rows = ExtStatUserNode::where('user_id', 5)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([110, 220], [(int)$rows[0]->u, (int)$rows[0]->d]);
        $this->assertSame(0, ExtStatUserNode::where('user_id', 7)->count());
    }

    public function testTrafficFetchDispatchesTheRecorder()
    {
        Bus::fake();
        $node = $this->makeNode('vless', ['rate' => '2']);
        (new UserService())->trafficFetch($node->toArray(), 'vless', [1 => [10, 20]]);
        Bus::assertDispatched(RecordUserNodeTrafficJob::class);

        config(['v2board.node_user_stat_enable' => 0]);
        Bus::fake();
        (new UserService())->trafficFetch($node->toArray(), 'vless', [1 => [10, 20]]);
        Bus::assertNotDispatched(RecordUserNodeTrafficJob::class);
    }

    public function testNodePushEndToEnd()
    {
        config(['v2board.server_token' => 'node-token-123456']);
        $user = $this->createUser(['transfer_enable' => 1024 ** 3]);
        $node = $this->makeNode('trojan', ['rate' => '1']);
        $this->postJson('/api/v1/server/UniProxy/push?token=node-token-123456&node_type=trojan&node_id=' . $node->id, [
            $user->id => [1000, 3000],
        ])->assertOk();
        $row = ExtStatUserNode::where('user_id', $user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('trojan', $row->server_type);
        $this->assertSame((int)$node->id, (int)$row->server_id);
        $this->assertSame(4000, (int)$row->u + (int)$row->d);
    }

    private function seedTraffic(int $userId, array $nodeA, array $nodeB): void
    {
        UserNodeTraffic::record([$userId => [100, 900]], $nodeA[0], $nodeA[1], '1', $this->day('2026-11-30'));
        UserNodeTraffic::record([$userId => [200, 800]], $nodeA[0], $nodeA[1], '1', $this->day('2026-12-01'));
        UserNodeTraffic::record([$userId => [50, 50]], $nodeB[0], $nodeB[1], '3', $this->day('2026-12-01'));
        UserNodeTraffic::record([$userId => [1, 1]], $nodeA[0], $nodeA[1], '1', $this->day('2026-10-01'));
        UserNodeTraffic::record([$userId + 1000 => [5, 5]], $nodeA[0], $nodeA[1], '1', $this->day('2026-12-01'));
    }

    public function testUserEndpointByDayAndMonth()
    {
        $user = $this->createUser();
        $a = $this->makeNode('vless', ['name' => 'Tokyo']);
        $b = $this->makeNode('hysteria', ['name' => 'Seoul']);
        $this->seedTraffic($user->id, ['vless', $a->id], ['hysteria', $b->id]);

        $res = $this->getJson('/api/v1/user/ext/node-traffic/fetch?period=day&start=2026-11-30&end=2026-12-01', $this->asUser($user))->assertOk();
        $data = $res->json('data');
        $this->assertSame(['Tokyo', 'Seoul'], array_column($data['nodes'], 'name'));
        $this->assertSame(2000, $data['nodes'][0]['total']);
        $this->assertSame(300, $data['nodes'][1]['charged']);
        $this->assertSame(2100, $data['total']['total']);
        $this->assertSame(2300, $data['total']['charged']);
        $this->assertSame(['2026-12-01', '2026-12-01', '2026-11-30'], array_column($data['rows'], 'date'));
        $this->assertArrayNotHasKey('host', $data['nodes'][0]);

        $res = $this->getJson('/api/v1/user/ext/node-traffic/fetch?period=month&start=2026-10-01&end=2026-12-31', $this->asUser($user))->assertOk();
        $rows = collect($res->json('data.rows'));
        $this->assertSame(['2026-12', '2026-12', '2026-11', '2026-10'], $rows->pluck('date')->all());
        $this->assertSame(2102, $res->json('data.total.total'));
    }

    public function testUserEndpointValidationAndVisibility()
    {
        $user = $this->createUser();
        $this->getJson('/api/v1/user/ext/node-traffic/fetch?start=2026-12-10&end=2026-12-01', $this->asUser($user))->assertStatus(422);
        $this->getJson('/api/v1/user/ext/node-traffic/fetch?start=2024-01-01&end=2026-12-01', $this->asUser($user))->assertStatus(422);
        $this->getJson('/api/v1/user/ext/node-traffic/fetch?period=year', $this->asUser($user))->assertStatus(422);
        $this->getJson('/api/v1/user/ext/node-traffic/fetch')->assertStatus(403);
        $this->getJson('/api/v1/user/ext/node-traffic/fetch', $this->asUser($user))->assertOk()->assertJsonPath('data.period', 'day');

        config(['v2board.node_user_stat_user_visible' => 0]);
        $this->getJson('/api/v1/user/ext/node-traffic/fetch', $this->asUser($user))->assertStatus(403);
    }

    public function testDeletedNodeHasNoName()
    {
        $user = $this->createUser();
        UserNodeTraffic::record([$user->id => [1, 1]], 'vless', 999999, '1', strtotime(date('Y-m-d')));
        $res = $this->getJson('/api/v1/user/ext/node-traffic/fetch', $this->asUser($user))->assertOk();
        $this->assertNull($res->json('data.nodes.0.name'));
    }

    public function testAdminUserTrafficAndTopUsers()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['email' => 'traffic@example.com']);
        $a = $this->makeNode('vless');
        $b = $this->makeNode('vless');
        $this->seedTraffic($user->id, ['vless', $a->id], ['vless', $b->id]);
        $base = '/api/v1/' . $this->adminPath() . '/ext/nodes/';

        $res = $this->getJson($base . 'user-traffic?email=traffic@example.com&period=month&start=2026-11-01&end=2026-12-31', $this->asUser($admin))->assertOk();
        $this->assertSame($user->id, $res->json('data.user.id'));
        $this->assertSame(2100, $res->json('data.total.total'));
        $this->getJson($base . 'user-traffic?user_id=99999999', $this->asUser($admin))->assertStatus(500);
        $this->getJson($base . 'user-traffic?user_id=' . $user->id, $this->asUser($user))->assertStatus(403);

        $res = $this->getJson($base . 'top-users?type=vless&id=' . $a->id . '&start=2026-11-01&end=2026-12-31', $this->asUser($admin))->assertOk();
        $this->assertSame([$user->id, $user->id + 1000], array_column($res->json('data'), 'user_id'));
        $this->assertSame('traffic@example.com', $res->json('data.0.email'));
        $this->assertSame(2000, $res->json('data.0.total'));
    }

    public function testCleanupHonoursRetention()
    {
        UserNodeTraffic::record([1 => [1, 1]], 'vless', 1, '1', strtotime(date('Y-m-d')) - 200 * 86400);
        UserNodeTraffic::record([1 => [1, 1]], 'vless', 1, '1', strtotime(date('Y-m-d')));
        config(['v2board.node_user_stat_retention_days' => 0]);
        $this->artisan('nodes:cleanup')->assertExitCode(0);
        $this->assertSame(2, ExtStatUserNode::count());
        config(['v2board.node_user_stat_retention_days' => 180]);
        $this->artisan('nodes:cleanup')->assertExitCode(0);
        $this->assertSame(1, ExtStatUserNode::count());
    }

    public function testPublicConfigFlag()
    {
        $this->assertSame(['nodes' => ['user_traffic' => true]], \App\Ext\PublicConfig\Nodes::get('user'));
        $this->assertSame([], \App\Ext\PublicConfig\Nodes::get('admin'));
    }
}
