<?php

namespace Tests\Feature\Auth;

use App\Ext\TwoFactor\Totp;
use App\Ext\TwoFactor\TwoFactorService;
use App\Models\UserTwoFactor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;

class TwoFactorEnrolTest extends TwoFactorTestCase
{
    public function testEndpointsRequireLogin()
    {
        $this->getJson('/api/v1/user/ext/2fa/status')->assertStatus(403);
        $this->postJson('/api/v1/user/ext/2fa/setup')->assertStatus(403);
        $this->postJson('/api/v1/user/ext/2fa/enable', ['code' => '123456'])->assertStatus(403);
    }

    public function testEnrolVerifyDisableFlow()
    {
        Event::fake(['ext.auth.two_factor_changed']);
        $user = $this->createUser(['email' => 'alice@example.com', 'password' => 'password123']);
        $h = $this->asUser($user);

        $status = $this->getJson('/api/v1/user/ext/2fa/status', $h)->assertOk()->json('data');
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['pending']);

        $setup = $this->postJson('/api/v1/user/ext/2fa/setup', [], $h)->assertOk()->json('data');
        $secret = $setup['secret'];
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertStringStartsWith('otpauth://totp/', $setup['uri']);
        $this->assertStringContainsString('secret=' . $secret, $setup['uri']);
        $this->assertStringContainsString('alice%40example.com', $setup['uri']);
        $this->assertFalse(TwoFactorService::isEnabled($user));
        $this->assertTrue($this->getJson('/api/v1/user/ext/2fa/status', $h)->json('data.pending'));

        // stored encrypted, never in plain text
        $row = UserTwoFactor::where('user_id', $user->id)->first();
        $this->assertNotSame($secret, $row->secret);
        $this->assertSame($secret, Crypt::decryptString($row->secret));

        $this->postJson('/api/v1/user/ext/2fa/enable', ['code' => '000000'], $h)->assertStatus(400)->assertJson(['reason' => 'invalid_code']);
        $this->postJson('/api/v1/user/ext/2fa/enable', [], $h)->assertStatus(422);

        $res = $this->postJson('/api/v1/user/ext/2fa/enable', ['code' => Totp::code($secret, Totp::step())], $h)->assertOk();
        $codes = $res->json('data.recovery_codes');
        $this->assertCount(10, $codes);
        $this->assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $code);
        }
        $this->assertTrue(TwoFactorService::isEnabled($user));
        Event::assertDispatched('ext.auth.two_factor_changed', function ($e, $payload) use ($user) {
            return $payload[0] === ['user_id' => $user->id, 'action' => 'enabled'];
        });

        // recovery codes are stored hashed
        $stored = UserTwoFactor::where('user_id', $user->id)->value('recovery_codes');
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $stored);
            $this->assertStringNotContainsString(str_replace('-', '', $code), $stored);
        }

        $status = $this->getJson('/api/v1/user/ext/2fa/status', $h)->assertOk()->json('data');
        $this->assertTrue($status['enabled']);
        $this->assertSame(10, $status['recovery_remaining']);
        $this->assertArrayNotHasKey('secret', $status);

        // no second setup while enabled
        $this->postJson('/api/v1/user/ext/2fa/setup', [], $h)->assertStatus(400)->assertJson(['reason' => 'already_enabled']);

        // disable needs password + code
        $this->postJson('/api/v1/user/ext/2fa/disable', ['code' => $this->nextCode($user, $secret)], $h)->assertStatus(422);
        $this->postJson('/api/v1/user/ext/2fa/disable', ['code' => $this->nextCode($user, $secret), 'password' => 'wrongpass1'], $h)
            ->assertStatus(400)->assertJson(['reason' => 'invalid_password']);
        $this->postJson('/api/v1/user/ext/2fa/disable', ['code' => '111111', 'password' => 'password123'], $h)
            ->assertStatus(400)->assertJson(['reason' => 'invalid_code']);
        $this->assertTrue(TwoFactorService::isEnabled($user));
        $this->postJson('/api/v1/user/ext/2fa/disable', ['code' => $this->nextCode($user, $secret), 'password' => 'password123'], $h)->assertOk();
        $this->assertFalse(TwoFactorService::isEnabled($user));
        $this->assertNull(UserTwoFactor::where('user_id', $user->id)->first());
        Event::assertDispatched('ext.auth.two_factor_changed', function ($e, $payload) {
            return $payload[0]['action'] === 'disabled';
        });
    }

    public function testDisableWithRecoveryCode()
    {
        $user = $this->createUser(['password' => 'password123']);
        [, $codes] = $this->enrol($user);
        $this->postJson('/api/v1/user/ext/2fa/disable', ['code' => strtoupper($codes[3]), 'password' => 'password123'], $this->asUser($user))->assertOk();
        $this->assertFalse(TwoFactorService::isEnabled($user));
    }

    public function testVerifyRejectsReuseOfSameStep()
    {
        $user = $this->createUser();
        [$secret] = $this->enrol($user);
        $code = $this->nextCode($user, $secret);
        $this->assertTrue(TwoFactorService::verify($user, $code));
        $this->assertFalse(TwoFactorService::verify($user, $code), 'same code must not be accepted twice');
        // the enrolment code itself cannot be replayed either
        $record = UserTwoFactor::where('user_id', $user->id)->first();
        $this->assertFalse(TwoFactorService::verify($user, Totp::code($secret, (int)$record->last_used_step)));
        $this->assertFalse(TwoFactorService::verify($user, Totp::code($secret, Totp::step() - 5)));
    }

    public function testRecoveryCodesAreSingleUse()
    {
        $user = $this->createUser();
        [, $codes] = $this->enrol($user);
        $this->assertTrue(TwoFactorService::verify($user, $codes[0]));
        $this->assertFalse(TwoFactorService::verify($user, $codes[0]));
        // normalisation: case, spaces and dashes do not matter
        $this->assertTrue(TwoFactorService::verify($user, ' ' . strtoupper(str_replace('-', ' ', $codes[1])) . ' '));
        $this->assertFalse(TwoFactorService::verify($user, $codes[1]));
        $this->assertSame(8, TwoFactorService::status($user)['recovery_remaining']);
        $this->assertFalse(TwoFactorService::verify($user, 'aaaaa-bbbbb'));
    }

    public function testRegenerateRecoveryCodes()
    {
        $user = $this->createUser();
        [$secret, $old] = $this->enrol($user);
        $h = $this->asUser($user);
        $this->postJson('/api/v1/user/ext/2fa/recovery_codes', ['code' => '000000'], $h)->assertStatus(400);
        $new = $this->postJson('/api/v1/user/ext/2fa/recovery_codes', ['code' => $this->nextCode($user, $secret)], $h)
            ->assertOk()->json('data.recovery_codes');
        $this->assertCount(10, $new);
        $this->assertFalse(TwoFactorService::verify($user, $old[0]));
        $this->assertTrue(TwoFactorService::verify($user, $new[0]));
    }

    public function testFailuresLockVerification()
    {
        $user = $this->createUser();
        [$secret] = $this->enrol($user);
        for ($i = 0; $i < TwoFactorService::FAIL_LIMIT; $i++) {
            $this->assertFalse(TwoFactorService::verify($user, 'zzzzz-zzzzz'));
        }
        $this->assertTrue(TwoFactorService::isLocked($user->id));
        $this->assertFalse(TwoFactorService::verify($user, $this->nextCode($user, $secret)), 'locked even with a valid code');
    }

    public function testEnrolmentSwitch()
    {
        config(['v2board.two_factor_enable' => 0]);
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/2fa/setup', [], $this->asUser($user))->assertStatus(400)->assertJson(['reason' => 'disabled']);
        // existing enrolments keep working when the switch is turned off
        config(['v2board.two_factor_enable' => 1]);
        $other = $this->createUser();
        $this->enrol($other);
        config(['v2board.two_factor_enable' => 0]);
        $this->assertTrue(TwoFactorService::isEnabled($other));
    }

    public function testSetupCanBeRestartedWhilePending()
    {
        $user = $this->createUser();
        $h = $this->asUser($user);
        $first = $this->postJson('/api/v1/user/ext/2fa/setup', [], $h)->json('data.secret');
        $second = $this->postJson('/api/v1/user/ext/2fa/setup', [], $h)->json('data.secret');
        $this->assertNotSame($first, $second);
        $this->postJson('/api/v1/user/ext/2fa/enable', ['code' => Totp::code($first, Totp::step())], $h)->assertStatus(400);
        $this->postJson('/api/v1/user/ext/2fa/enable', ['code' => Totp::code($second, Totp::step())], $h)->assertOk();
        $this->assertSame(1, UserTwoFactor::where('user_id', $user->id)->count());
    }
}
