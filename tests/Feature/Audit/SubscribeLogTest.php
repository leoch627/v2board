<?php

namespace Tests\Feature\Audit;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\AdminAuditLog;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\Audit\SubscribeLogService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\DatabaseTestCase;

class SubscribeLogTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        // keep rate limiting out of the way
        config(['v2board.rate_limit_enable' => 0]);
    }

    private function subscriber(array $attributes = []): User
    {
        return $this->createUser(array_merge(['transfer_enable' => 1024 ** 3, 'expired_at' => time() + 86400], $attributes));
    }

    private function pull(User $user, string $ip, string $ua = 'TestClient/1.0')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/api/v1/client/subscribe?token=' . $user->token, ['User-Agent' => $ua]);
    }

    private function enableLeakDetection(string $action, int $threshold = 2): void
    {
        config([
            'v2board.sub_leak_detect_enable' => 1,
            'v2board.sub_leak_ip_threshold' => $threshold,
            'v2board.sub_leak_window_minutes' => 60,
            'v2board.sub_leak_action' => $action,
            'v2board.telegram_bot_enable' => 1,
        ]);
    }

    public function testSuccessfulPullIsLogged()
    {
        $user = $this->subscriber();
        $this->pull($user, '203.0.113.10', str_repeat('U', 400))->assertOk();
        $log = SubscribeLog::where('user_id', $user->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('203.0.113.10', $log->ip);
        $this->assertSame(255, mb_strlen($log->user_agent));
        $this->assertSame('general', $log->client);
        $this->assertEqualsWithDelta(time(), $log->created_at, 5);
    }

    public function testFailedPullsAreNotLogged()
    {
        $expired = $this->subscriber(['expired_at' => time() - 10]);
        $this->pull($expired, '203.0.113.11')->assertOk(); // empty body, user not available
        $this->get('/api/v1/client/subscribe?token=invalid')->assertStatus(403);
        $this->assertSame(0, SubscribeLog::where('user_id', $expired->id)->count());
    }

    public function testLoggingCanBeDisabled()
    {
        config(['v2board.sub_log_enable' => 0]);
        $user = $this->subscriber();
        $this->pull($user, '203.0.113.12')->assertOk();
        $this->assertSame(0, SubscribeLog::where('user_id', $user->id)->count());
    }

    public function testLeakDetectionNotifiesOncePerWindow()
    {
        $this->enableLeakDetection('notify');
        $admin = $this->createAdmin(['telegram_id' => 123456]);
        $user = $this->subscriber();
        $token = $user->token;

        $this->pull($user, '203.0.113.1')->assertOk();
        $this->pull($user, '203.0.113.2')->assertOk();
        $this->pull($user, '203.0.113.2')->assertOk(); // same IP doesn't count twice
        Bus::assertNotDispatched(SendEmailJob::class);

        $this->pull($user, '203.0.113.3')->assertOk(); // 3 distinct > threshold 2
        Bus::assertDispatched(SendEmailJob::class, 1);
        Bus::assertDispatched(SendEmailJob::class, function ($job) use ($user) {
            $params = (function () {
                return $this->params;
            })->call($job);
            return $params['email'] === $user->email && $params['template_name'] === 'notify';
        });
        Bus::assertDispatched(SendTelegramJob::class, 1);

        // debounce: more IPs in the same window -> no new alert
        $this->pull($user, '203.0.113.4')->assertOk();
        $this->pull($user, '203.0.113.5')->assertOk();
        Bus::assertDispatched(SendEmailJob::class, 1);
        Bus::assertDispatched(SendTelegramJob::class, 1);

        // notify only: token untouched
        $this->assertSame($token, $user->fresh()->token);
    }

    public function testLeakDetectionResetsSubscription()
    {
        $this->enableLeakDetection('reset');
        $user = $this->subscriber();
        $oldToken = $user->token;
        $oldUuid = $user->uuid;
        Cache::put("otp_{$oldToken}", 'otp-value', 600);
        Cache::put('otpn_otp-value', $oldToken, 600);

        $this->pull($user, '203.0.113.1')->assertOk();
        $this->pull($user, '203.0.113.2')->assertOk();
        $this->pull($user, '203.0.113.3')->assertOk();

        $fresh = $user->fresh();
        $this->assertNotSame($oldToken, $fresh->token);
        $this->assertNotSame($oldUuid, $fresh->uuid);
        $this->assertNull(Cache::get("otp_{$oldToken}"));
        $this->assertNull(Cache::get('otpn_otp-value'));
        Bus::assertDispatched(SendEmailJob::class, 1);

        // the leaked link is dead, the new one works
        $this->get('/api/v1/client/subscribe?token=' . $oldToken)->assertStatus(403);
        $this->pull($fresh, '203.0.113.9')->assertOk();
    }

    public function testIpv6IsGroupedPer64()
    {
        $this->enableLeakDetection('notify', 1);
        $user = $this->subscriber();
        $this->pull($user, '2400:cb00:1:2::1')->assertOk();
        $this->pull($user, '2400:cb00:1:2::abcd')->assertOk();
        $this->pull($user, '2400:cb00:1:2:ffff:1:2:3')->assertOk();
        Bus::assertNotDispatched(SendEmailJob::class);
        $this->pull($user, '2400:cb00:1:3::1')->assertOk();
        Bus::assertDispatched(SendEmailJob::class, 1);
        $this->assertSame('2400:cb00:1:2::/64', SubscribeLogService::ipGroup('2400:cb00:1:2:ffff:1:2:3'));
        $this->assertSame('203.0.113.1', SubscribeLogService::ipGroup('203.0.113.1'));
    }

    public function testDetectionDisabledByDefault()
    {
        $user = $this->subscriber();
        for ($i = 1; $i <= 15; $i++) {
            $this->pull($user, '203.0.113.' . $i)->assertOk();
        }
        Bus::assertNotDispatched(SendEmailJob::class);
        $this->assertSame(15, SubscribeLog::where('user_id', $user->id)->count());
    }

    public function testUserSeesOnlyOwnLogs()
    {
        $alice = $this->subscriber();
        $bob = $this->subscriber();
        $this->pull($alice, '203.0.113.21', 'ClashForAndroid/2.5')->assertOk();
        $this->pull($alice, '203.0.113.22')->assertOk();
        $this->pull($bob, '203.0.113.99')->assertOk();

        $res = $this->getJson('/api/v1/user/ext/subscribe-log/fetch', $this->asUser($alice))->assertOk();
        $list = $res->json('data.list');
        $this->assertCount(2, $list);
        $this->assertSame(2, $res->json('data.distinct_ip_24h'));
        $this->assertNotContains('203.0.113.99', array_column($list, 'ip'));
        $this->assertArrayNotHasKey('user_id', $list[0]);

        // input "user" can't be spoofed to read someone else's logs
        $res = $this->getJson('/api/v1/user/ext/subscribe-log/fetch?user[id]=' . $bob->id, $this->asUser($alice))->assertOk();
        $this->assertNotContains('203.0.113.99', array_column($res->json('data.list'), 'ip'));

        $this->getJson('/api/v1/user/ext/subscribe-log/fetch?limit=1', $this->asUser($alice))
            ->assertOk()
            ->assertJsonCount(1, 'data.list');
        $this->getJson('/api/v1/user/ext/subscribe-log/fetch?limit=999', $this->asUser($alice))->assertStatus(422);
        $this->getJson('/api/v1/user/ext/subscribe-log/fetch')->assertStatus(403);
    }

    public function testAdminSubscribeLogAndSuspiciousList()
    {
        $admin = $this->createAdmin();
        $leaky = $this->subscriber(['email' => 'leaky' . uniqid() . '@example.com']);
        $normal = $this->subscriber();
        foreach (['203.0.113.31', '203.0.113.32', '203.0.113.33'] as $ip) {
            $this->pull($leaky, $ip)->assertOk();
        }
        $this->pull($normal, '203.0.113.40')->assertOk();
        $this->pull($normal, '203.0.113.41')->assertOk();
        SubscribeLog::insert(['user_id' => $normal->id, 'ip' => '203.0.113.42', 'created_at' => time() - 3 * 86400]);

        $base = '/api/v1/' . $this->adminPath();
        $res = $this->getJson($base . '/ext/audit/sub-log/fetch?user_id=' . $leaky->id, $this->asUser($admin))->assertOk();
        $this->assertSame(3, $res->json('total'));
        $this->assertSame($leaky->email, $res->json('data.0.email'));

        $res = $this->getJson($base . '/ext/audit/sub-log/fetch?email=' . urlencode(substr($leaky->email, 0, 10)), $this->asUser($admin))->assertOk();
        $this->assertSame(3, $res->json('total'));

        $res = $this->getJson($base . '/ext/audit/sub-log/fetch?ip=203.0.113.4', $this->asUser($admin))->assertOk();
        $this->assertSame(3, $res->json('total'));

        $res = $this->getJson($base . '/ext/audit/sub-log/suspicious?hours=24', $this->asUser($admin))->assertOk();
        $this->assertSame($leaky->id, $res->json('data.0.user_id'));
        $this->assertSame(3, $res->json('data.0.distinct_ips'));
        $this->assertSame($normal->id, $res->json('data.1.user_id'));
        $this->assertSame(2, $res->json('data.1.distinct_ips')); // the 3-day-old row is outside the window

        $res = $this->getJson($base . '/ext/audit/sub-log/suspicious?hours=24&min_ips=3', $this->asUser($admin))->assertOk();
        $this->assertCount(1, $res->json('data'));

        $this->getJson($base . '/ext/audit/sub-log/fetch?user_id[]=1', $this->asUser($admin))->assertStatus(422);
        $this->getJson($base . '/ext/audit/sub-log/suspicious?hours=99999', $this->asUser($admin))->assertStatus(422);
    }

    public function testNonAdminCannotReadSubscribeLogs()
    {
        $user = $this->subscriber();
        $base = '/api/v1/' . $this->adminPath();
        foreach (['/ext/audit/sub-log/fetch', '/ext/audit/sub-log/suspicious'] as $path) {
            $this->getJson($base . $path, $this->asUser($user))->assertStatus(403);
            $this->getJson($base . $path)->assertStatus(403);
        }
    }

    public function testCleanupCommandHonoursRetention()
    {
        $now = time();
        AdminAuditLog::insert([
            ['admin_id' => 1, 'admin_email' => 'a@x', 'method' => 'POST', 'path' => 'p', 'action' => 'old', 'status_code' => 200, 'created_at' => $now - 200 * 86400],
            ['admin_id' => 1, 'admin_email' => 'a@x', 'method' => 'POST', 'path' => 'p', 'action' => 'new', 'status_code' => 200, 'created_at' => $now - 10 * 86400],
        ]);
        SubscribeLog::insert([
            ['user_id' => 1, 'ip' => '1.1.1.1', 'created_at' => $now - 40 * 86400],
            ['user_id' => 1, 'ip' => '1.1.1.2', 'created_at' => $now - 5 * 86400],
        ]);
        $this->artisan('audit:cleanup')->assertExitCode(0);
        $this->assertSame(['new'], AdminAuditLog::pluck('action')->all());
        $this->assertSame(['1.1.1.2'], SubscribeLog::pluck('ip')->all());

        // 0 = keep forever
        config(['v2board.audit_log_retention_days' => 0, 'v2board.sub_log_retention_days' => 0]);
        AdminAuditLog::insert(['admin_id' => 1, 'admin_email' => 'a@x', 'method' => 'POST', 'path' => 'p', 'action' => 'ancient', 'status_code' => 200, 'created_at' => 1]);
        $this->artisan('audit:cleanup')->assertExitCode(0);
        $this->assertSame(1, AdminAuditLog::where('action', 'ancient')->count());

        // custom retention
        config(['v2board.sub_log_retention_days' => 3]);
        $this->artisan('audit:cleanup')->assertExitCode(0);
        $this->assertSame(0, SubscribeLog::count());
    }

    public function testRecordNeverThrows()
    {
        $request = \Illuminate\Http\Request::create('/x', 'GET');
        SubscribeLogService::record($request, null);
        SubscribeLogService::record($request, (object)['id' => 'not-a-number-and-no-table-match' . str_repeat('x', 100)]);
        $this->assertTrue(true);
    }
}
