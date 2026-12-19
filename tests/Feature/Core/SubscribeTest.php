<?php

namespace Tests\Feature\Core;

use App\Models\ServerShadowsocks;
use App\Models\User;

/** /client/subscribe returns configs only for users with an active plan. */
class SubscribeTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.show_subscribe_method' => 0, 'v2board.show_info_to_server_enable' => 0, 'v2board.sub_log_enable' => 0]);
    }

    private function server(array $attributes = []): ServerShadowsocks
    {
        $server = new ServerShadowsocks();
        $server->forceFill(array_merge([
            'group_id' => ['5'],
            'name' => 'node-' . uniqid(),
            'rate' => '1',
            'host' => 'node.example.test',
            'port' => '8388',
            'server_port' => 8388,
            'cipher' => 'aes-256-gcm',
            'show' => 1,
            'sort' => 1,
        ], $attributes));
        $server->save();
        return $server;
    }

    private function subscriber(array $attributes = []): User
    {
        $plan = $this->createPlan(['group_id' => 5]);
        return $this->createUser(array_merge([
            'plan_id' => $plan->id,
            'group_id' => 5,
            'transfer_enable' => 100 * self::GB,
            'expired_at' => time() + 86400,
        ], $attributes));
    }

    private function pull(User $user, string $ua = 'TestClient/1.0', array $query = [])
    {
        $query = http_build_query(array_merge(['token' => $user->token], $query));
        return $this->get('/api/v1/client/subscribe?' . $query, ['User-Agent' => $ua]);
    }

    public function testActiveUserGetsTheirGroupsNodes()
    {
        $mine = $this->server(['name' => 'mine-hk']);
        $this->server(['name' => 'other-group', 'group_id' => ['9']]);
        $this->server(['name' => 'hidden', 'show' => 0]);
        $user = $this->subscriber();

        $response = $this->pull($user);
        $response->assertOk();
        $uris = base64_decode($response->getContent(), true);
        $this->assertNotFalse($uris);
        $this->assertStringContainsString('ss://', $uris);
        $this->assertStringContainsString('node.example.test:8388', $uris);
        $this->assertStringContainsString('#mine-hk', $uris);
        $this->assertStringNotContainsString('other-group', $uris);
        $this->assertStringNotContainsString('hidden', $uris);
    }

    public function testOneTimePlanUserWithoutExpiryGetsNodes()
    {
        $this->server(['name' => 'forever']);
        $user = $this->subscriber(['expired_at' => null]);
        $this->assertStringContainsString('#forever', base64_decode($this->pull($user)->getContent()));
    }

    public function testBannedExpiredOrEmptyUsersGetNothing()
    {
        $this->server(['name' => 'secret-node']);
        $users = [
            'banned' => $this->subscriber(['banned' => 1]),
            'expired' => $this->subscriber(['expired_at' => time() - 60]),
            'no traffic' => $this->subscriber(['transfer_enable' => 0]),
        ];
        foreach ($users as $case => $user) {
            $response = $this->pull($user);
            $response->assertOk();
            $this->assertSame('', $response->getContent(), $case);
        }
    }

    public function testInvalidTokenIsRejected()
    {
        $this->get('/api/v1/client/subscribe')->assertStatus(403);
        $this->get('/api/v1/client/subscribe?token=not-a-real-token')->assertStatus(403);
        $this->get('/api/v1/client/subscribe?token[]=x')->assertStatus(403);
    }
}
