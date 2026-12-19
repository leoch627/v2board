<?php

namespace Tests\Feature\Auth;

use App\Ext\TwoFactor\Totp;
use App\Ext\TwoFactor\TwoFactorService;
use Illuminate\Support\Facades\Event;

class TwoFactorAdminTest extends TwoFactorTestCase
{
    public function testForceOffAllowsAdminsWithout2fa()
    {
        $admin = $this->createAdmin();
        $this->getJson($this->adminUrl('/ext/settings/fetch'), $this->asUser($admin))->assertOk();
    }

    public function testForceBlocksAdminsWithout2faButAllowsEnrolment()
    {
        config(['v2board.two_factor_admin_force' => 1, 'v2board.two_factor_enable' => 0]);
        $admin = $this->createAdmin(['password' => 'password123']);
        $h = $this->asUser($admin);

        $res = $this->getJson($this->adminUrl('/ext/settings/fetch'), $h)->assertStatus(400);
        $this->assertTrue($res->json('two_factor_enrol_required'));
        $this->assertStringContainsString('两步验证', $res->json('message'));
        $this->getJson($this->adminUrl('/user/fetch'), $h)->assertStatus(400);

        // own enrolment endpoints stay reachable (even with user enrolment switched off)
        $status = $this->getJson($this->adminUrl('/ext/2fa/self/status'), $h)->assertOk()->json('data');
        $this->assertTrue($status['admin_forced']);
        $this->assertFalse($status['enabled']);
        $secret = $this->postJson($this->adminUrl('/ext/2fa/self/setup'), [], $h)->assertOk()->json('data.secret');
        $this->postJson($this->adminUrl('/ext/2fa/self/enable'), ['two_factor_code' => Totp::code($secret, Totp::step())], $h)
            ->assertOk()->assertJsonCount(10, 'data.recovery_codes');

        $this->getJson($this->adminUrl('/ext/settings/fetch'), $h)->assertOk();

        // forced admins cannot switch 2FA off again
        $this->postJson($this->adminUrl('/ext/2fa/self/disable'), ['two_factor_code' => $this->nextCode($admin, $secret), 'password' => 'password123'], $h)
            ->assertStatus(400)->assertJson(['reason' => 'admin_forced']);
        $this->assertTrue(TwoFactorService::isEnabled($admin));
    }

    public function testForceDoesNotAffectUserRoutesOrNonAdmins()
    {
        config(['v2board.two_factor_admin_force' => 1]);
        $user = $this->createUser();
        $this->getJson('/api/v1/user/info', $this->asUser($user))->assertOk();
        $this->getJson($this->adminUrl('/ext/settings/fetch'), $this->asUser($user))->assertStatus(403);
        $this->getJson($this->adminUrl('/ext/2fa/self/status'), $this->asUser($user))->assertStatus(403);
    }

    public function testAdminLoginNeedsCode()
    {
        $admin = $this->createAdmin(['email' => 'root@example.com']);
        [$secret] = $this->enrol($admin);
        $res = $this->postJson('/api/v1/passport/auth/login', ['email' => 'root@example.com', 'password' => 'password123'])->assertStatus(400);
        $this->assertNull($res->json('data.is_admin'));
        $res = $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $res->json('data.challenge'), 'code' => $this->nextCode($admin, $secret)])->assertOk();
        $this->assertEquals(1, $res->json('data.is_admin'));
    }

    public function testAdminCanListAndResetUsers2fa()
    {
        Event::fake(['ext.auth.two_factor_changed']);
        config(['v2board.two_factor_admin_force' => 1]);
        $admin = $this->createAdmin();
        $this->enrol($admin);
        $alice = $this->createUser(['email' => 'alice-2fa@example.com']);
        $bob = $this->createUser(['email' => 'bob-2fa@example.com']);
        $this->enrol($alice);
        TwoFactorService::beginSetup($bob); // pending only

        $h = $this->asUser($admin);
        $res = $this->getJson($this->adminUrl('/ext/2fa/fetch?keyword=alice-2fa'), $h)->assertOk();
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame($alice->id, $res->json('data.list.0.user_id'));
        $this->assertSame(['user_id', 'email', 'is_admin', 'enabled_at'], array_keys($res->json('data.list.0')));
        $this->assertSame(0, $this->getJson($this->adminUrl('/ext/2fa/fetch?keyword=bob-2fa'), $h)->json('data.total'));
        $this->assertContains($alice->id, array_column($this->getJson($this->adminUrl('/ext/2fa/fetch?keyword=' . $alice->id), $h)->json('data.list'), 'user_id'));
        $this->getJson($this->adminUrl('/ext/2fa/fetch?keyword[]=x&current[]=1'), $h)->assertOk();
        $this->assertStringNotContainsString('secret', $this->getJson($this->adminUrl('/ext/2fa/fetch'), $h)->getContent());

        $this->postJson($this->adminUrl('/ext/2fa/reset'), ['user_id' => $alice->id], $h)->assertOk();
        $this->assertFalse(TwoFactorService::isEnabled($alice));
        Event::assertDispatched('ext.auth.two_factor_changed', function ($e, $p) use ($alice) {
            return $p[0] === ['user_id' => $alice->id, 'action' => 'reset'];
        });
        // alice can log in with her password again
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'alice-2fa@example.com', 'password' => 'password123'])->assertOk();

        $this->postJson($this->adminUrl('/ext/2fa/reset'), ['user_id' => $alice->id], $h)->assertStatus(404);
        $this->postJson($this->adminUrl('/ext/2fa/reset'), ['user_id' => 999999999], $h)->assertStatus(404);
        $this->postJson($this->adminUrl('/ext/2fa/reset'), ['user_id' => 'x'], $h)->assertStatus(422);
    }

    public function testAdminEndpointsRequireAdmin()
    {
        $user = $this->createUser();
        $this->getJson($this->adminUrl('/ext/2fa/fetch'))->assertStatus(403);
        $this->getJson($this->adminUrl('/ext/2fa/fetch'), $this->asUser($user))->assertStatus(403);
        $this->postJson($this->adminUrl('/ext/2fa/reset'), ['user_id' => $user->id], $this->asUser($user))->assertStatus(403);
    }

    public function testSettingsGroupsAreRegistered()
    {
        $admin = $this->createAdmin();
        $groups = collect($this->getJson($this->adminUrl('/ext/settings/fetch'), $this->asUser($admin))->assertOk()->json('data'));
        $tfa = $groups->firstWhere('group', 'two_factor');
        $this->assertNotNull($tfa);
        $this->assertArrayHasKey('two_factor_admin_force', $tfa['fields']);
        $captcha = $groups->firstWhere('group', 'captcha');
        $this->assertSame('password', $captcha['fields']['captcha_secret_key']['type']);
    }

    public function testAuditLogMasksAdminCodes()
    {
        $admin = $this->createAdmin();
        $h = $this->asUser($admin);
        $secret = $this->postJson($this->adminUrl('/ext/2fa/self/setup'), [], $h)->assertOk()->json('data.secret');
        $code = Totp::code($secret, Totp::step());
        $this->postJson($this->adminUrl('/ext/2fa/self/enable'), ['two_factor_code' => $code], $h)->assertOk();
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_admin_audit_log')) {
            $rows = \Illuminate\Support\Facades\DB::table('v2_admin_audit_log')->get()->toJson();
            $this->assertStringNotContainsString($code, $rows);
        }
    }

    public function testArtisanResetCommand()
    {
        $admin = $this->createAdmin(['email' => 'lost-phone@example.com']);
        $this->enrol($admin);
        $this->artisan('ext:2fa-reset', ['email' => 'lost-phone@example.com'])->assertExitCode(0);
        $this->assertFalse(TwoFactorService::isEnabled($admin));
        $this->artisan('ext:2fa-reset', ['email' => 'nobody@example.com'])->assertExitCode(1);
    }
}
