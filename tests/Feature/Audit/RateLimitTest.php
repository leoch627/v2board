<?php

namespace Tests\Feature\Audit;

use App\Ext\Settings\RateLimitSettings;
use App\Services\Audit\RateLimitService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

class RateLimitTest extends DatabaseTestCase
{
    const IP = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); // no real mails / telegram
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
    }

    /** Set every limit to 0 (disabled), then apply $overrides. */
    private function limits(array $overrides): void
    {
        $values = [];
        foreach (RateLimitSettings::SCENES as $scene => [$label, $window, $dims]) {
            foreach ($dims as $dim => $max) {
                $values["v2board.rate_limit_{$scene}_{$dim}"] = 0;
            }
        }
        foreach ($overrides as $key => $value) {
            $values["v2board.{$key}"] = $value;
        }
        config($values);
    }

    private function statuses(int $times, callable $request): array
    {
        $codes = [];
        for ($i = 0; $i < $times; $i++) {
            $codes[] = $request($i)->getStatusCode();
        }
        return $codes;
    }

    private function assertLimitedAfter(int $allowed, array $codes)
    {
        foreach ($codes as $i => $code) {
            if ($i < $allowed) {
                $this->assertNotSame(429, $code, "request #{$i} should pass");
            } else {
                $this->assertSame(429, $code, "request #{$i} should be limited");
            }
        }
    }

    public function testLoginPerEmailReturns429WithRetryAfter()
    {
        $this->limits(['rate_limit_login_email' => 2, 'rate_limit_login_window' => 5]);
        $user = $this->createUser();
        $this->assertLimitedAfter(2, $this->statuses(3, function () use ($user) {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => strtoupper($user->email), 'password' => 'wrong-password']);
        }));
        $res = $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'password123']);
        $res->assertStatus(429)->assertExactJson(['message' => '请求过于频繁，请稍后再试']);
        $retry = (int)$res->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(300, $retry);

        // another email is not affected
        $other = $this->createUser();
        $this->postJson('/api/v1/passport/auth/login', ['email' => $other->email, 'password' => 'password123'])->assertOk();
    }

    public function testLoginPerIp()
    {
        $this->limits(['rate_limit_login_ip' => 3]);
        $this->assertLimitedAfter(3, $this->statuses(5, function ($i) {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => "nobody{$i}@example.com", 'password' => 'whatever1']);
        }));
        // a different client IP still passes
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
        $this->assertNotSame(429, $this->postJson('/api/v1/passport/auth/login', ['email' => 'x@example.com', 'password' => 'whatever1'])->getStatusCode());
    }

    public function testArrayEmailDoesNotBypassOrCrash()
    {
        $this->limits(['rate_limit_login_email' => 1]);
        $codes = $this->statuses(3, function () {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => ['a@example.com'], 'password' => 'x']);
        });
        foreach ($codes as $code) {
            $this->assertSame(422, $code); // rejected by validation, never a 500
        }
    }

    public function testRegisterPerIp()
    {
        $this->limits(['rate_limit_register_ip' => 2]);
        $this->assertLimitedAfter(2, $this->statuses(3, function ($i) {
            return $this->postJson('/api/v1/passport/auth/register', ['email' => "new{$i}@example.com", 'password' => 'password123']);
        }));
    }

    public function testForgetPerEmailAndIp()
    {
        $this->limits(['rate_limit_forget_email' => 2, 'rate_limit_forget_ip' => 3]);
        $this->assertLimitedAfter(2, $this->statuses(3, function () {
            return $this->postJson('/api/v1/passport/auth/forget', ['email' => 'f@example.com', 'email_code' => '000000', 'password' => 'password123']);
        }));
        // third distinct email from the same IP is the 4th IP hit -> IP limit (3) reached
        $this->assertNotSame(429, $this->postJson('/api/v1/passport/auth/forget', ['email' => 'g@example.com', 'email_code' => '000000', 'password' => 'password123'])->getStatusCode());
        $this->assertSame(429, $this->postJson('/api/v1/passport/auth/forget', ['email' => 'h@example.com', 'email_code' => '000000', 'password' => 'password123'])->getStatusCode());
    }

    public function testSendEmailVerifyPerEmail()
    {
        $this->limits(['rate_limit_email_verify_email' => 1]);
        $this->assertLimitedAfter(1, $this->statuses(2, function () {
            return $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'verify@example.com']);
        }));
    }

    public function testSendEmailVerifyPerIp()
    {
        $this->limits(['rate_limit_email_verify_ip' => 2]);
        $this->assertLimitedAfter(2, $this->statuses(3, function ($i) {
            return $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => "v{$i}@example.com"]);
        }));
    }

    public function testSubscribePerTokenAndPerIp()
    {
        $user = $this->createUser(['transfer_enable' => 1024 ** 3, 'expired_at' => time() + 86400]);
        $this->limits(['rate_limit_subscribe_token' => 2]);
        $this->assertLimitedAfter(2, $this->statuses(3, function () use ($user) {
            return $this->get('/api/v1/client/subscribe?token=' . $user->token);
        }));

        $this->limits(['rate_limit_subscribe_ip' => 2, 'rate_limit_subscribe_window' => 30]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertLimitedAfter(2, $this->statuses(3, function ($i) {
            return $this->get('/api/v1/client/subscribe?token=guess' . $i);
        }));
    }

    public function testCustomSubscribePathInWebGroupIsLimited()
    {
        Route::middleware('web')->namespace('App\\Http\\Controllers')->group(function () {
            Route::get('/my-custom-sub', 'V1\\Client\\ClientController@subscribe')->middleware('client');
        });
        $user = $this->createUser(['transfer_enable' => 1024 ** 3, 'expired_at' => time() + 86400]);
        $this->limits(['rate_limit_subscribe_token' => 1]);
        $this->assertLimitedAfter(1, $this->statuses(2, function () use ($user) {
            return $this->get('/my-custom-sub?token=' . $user->token);
        }));
    }

    public function testPublicEndpoints()
    {
        $this->limits(['rate_limit_public_ip' => 3]);
        $codes = $this->statuses(2, function () {
            return $this->postJson('/api/v1/passport/comm/pv', ['invite_code' => 'nope']);
        });
        $codes = array_merge($codes, $this->statuses(2, function () {
            return $this->getJson('/api/v1/guest/comm/config');
        }));
        $this->assertLimitedAfter(3, $codes);
    }

    public function testOrderPerUser()
    {
        $this->limits(['rate_limit_order_user' => 2]);
        $user = $this->createUser();
        $this->assertLimitedAfter(2, $this->statuses(3, function ($i) use ($user) {
            $path = $i % 2 ? '/api/v1/user/order/checkout' : '/api/v1/user/order/save';
            return $this->postJson($path, [], $this->asUser($user));
        }));
        // another user is not affected
        $other = $this->createUser();
        $this->assertNotSame(429, $this->postJson('/api/v1/user/order/save', [], $this->asUser($other))->getStatusCode());
        // unauthenticated requests are rejected by the auth middleware, not counted
        $this->postJson('/api/v1/user/order/save', [])->assertStatus(403);
    }

    public function testTicketPerUser()
    {
        $this->limits(['rate_limit_ticket_user' => 1]);
        $user = $this->createUser();
        $this->assertLimitedAfter(1, $this->statuses(3, function ($i) use ($user) {
            $path = $i % 2 ? '/api/v1/user/ticket/reply' : '/api/v1/user/ticket/save';
            return $this->postJson($path, [], $this->asUser($user));
        }));
    }

    public function testRedeemAndCouponPerUser()
    {
        $this->limits(['rate_limit_redeem_user' => 3]);
        $user = $this->createUser();
        $this->assertLimitedAfter(3, $this->statuses(5, function ($i) use ($user) {
            $path = $i % 2 ? '/api/v1/user/coupon/check' : '/api/v1/user/redeemgiftcard';
            return $this->postJson($path, ['code' => 'GUESS' . $i, 'giftcard' => 'GUESS' . $i], $this->asUser($user));
        }));
    }

    public function testQuickLoginPerIp()
    {
        $this->limits(['rate_limit_quick_login_ip' => 2]);
        $user = $this->createUser();
        $codes = [
            $this->postJson('/api/v1/user/getQuickLoginUrl', [], $this->asUser($user))->getStatusCode(),
            $this->getJson('/api/v1/passport/auth/token2Login?verify=guess')->getStatusCode(),
            $this->postJson('/api/v1/passport/auth/getQuickLoginUrl', [], $this->asUser($user))->getStatusCode(),
        ];
        $this->assertLimitedAfter(2, $codes);
    }

    public function testServerEndpointsAreNeverLimited()
    {
        $limits = [];
        foreach (RateLimitSettings::SCENES as $scene => [$label, $window, $dims]) {
            foreach ($dims as $dim => $max) {
                $limits["rate_limit_{$scene}_{$dim}"] = 1;
            }
        }
        $this->limits($limits);
        $paths = [
            '/api/v1/server/UniProxy/config?token=x&node_id=1&node_type=vmess',
            '/api/v1/server/UniProxy/user?token=x&node_id=1&node_type=vmess',
            '/api/v1/server/UniProxy/push?token=x&node_id=1&node_type=vmess',
        ];
        foreach ($paths as $path) {
            for ($i = 0; $i < 4; $i++) {
                $this->assertNotSame(429, $this->getJson($path)->getStatusCode(), $path);
                $this->assertNotSame(429, $this->postJson($path, ['email' => 'a@example.com'])->getStatusCode(), $path);
            }
        }
        // the V2 node controller exit()s on a bad token, so check its route without dispatching it
        foreach (['/api/v2/server/config', '/api/v1/server/UniProxy/config', '/api/v1/server/Deepbwork/user'] as $path) {
            $request = \Illuminate\Http\Request::create($path . '?token=x', 'GET', [], [], [], ['REMOTE_ADDR' => self::IP]);
            $route = app('router')->getRoutes()->match($request);
            $request->setRouteResolver(function () use ($route) {
                return $route;
            });
            $this->assertNull(RateLimitService::sceneFor($request), $path);
            $this->assertNull(RateLimitService::hitRequest($request), $path);
        }
    }

    public function testKillSwitchDisablesAllLimits()
    {
        $this->limits(['rate_limit_login_ip' => 1, 'rate_limit_login_email' => 1, 'rate_limit_enable' => 0]);
        foreach ($this->statuses(4, function () {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => 'k@example.com', 'password' => 'whatever1']);
        }) as $code) {
            $this->assertNotSame(429, $code);
        }
    }

    public function testPrivateIpIsNotLimitedPerIpByDefault()
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->limits(['rate_limit_login_ip' => 1]);
        foreach ($this->statuses(3, function ($i) {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => "p{$i}@example.com", 'password' => 'whatever1']);
        }) as $code) {
            $this->assertNotSame(429, $code);
        }
        // per-email still applies behind a proxy
        $this->limits(['rate_limit_login_email' => 1]);
        $this->assertLimitedAfter(1, $this->statuses(2, function () {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => 'same@example.com', 'password' => 'whatever1']);
        }));
        // and the private-IP exemption can be turned off
        $this->limits(['rate_limit_login_ip' => 1, 'rate_limit_skip_private_ip' => 0]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertLimitedAfter(1, $this->statuses(2, function ($i) {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => "q{$i}@example.com", 'password' => 'whatever1']);
        }));
    }

    public function testWhitelistedIpIsNotLimited()
    {
        $this->limits(['rate_limit_login_ip' => 1, 'rate_limit_whitelist' => "10.0.0.1\n198.51.100.0/24"]);
        foreach ($this->statuses(3, function ($i) {
            return $this->postJson('/api/v1/passport/auth/login', ['email' => "w{$i}@example.com", 'password' => 'whatever1']);
        }) as $code) {
            $this->assertNotSame(429, $code);
        }
    }

    public function testUnlimitedEndpointsAndDefaultsPass()
    {
        // defaults apply when nothing is configured; normal traffic passes
        $user = $this->createUser();
        for ($i = 0; $i < 5; $i++) {
            $this->getJson('/api/v1/user/info', $this->asUser($user))->assertOk();
        }
        $this->assertSame(10, (int)RateLimitSettings::value('rate_limit_login_email'));
        config(['v2board.rate_limit_login_email' => null]);
        $this->assertSame(10, (int)RateLimitSettings::value('rate_limit_login_email'));
    }

    public function testGenericAttemptApi()
    {
        $this->limits(['rate_limit_login_email' => 1]);
        $this->assertNull(RateLimitService::attempt('login', ['email' => 'api@example.com']));
        $this->assertIsInt(RateLimitService::attempt('login', ['email' => 'api@example.com']));
        $this->assertNull(RateLimitService::attempt('unknown-scene', ['email' => 'api@example.com']));
    }
}
