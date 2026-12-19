<?php

namespace Tests\Feature\Auth;

use App\Ext\OAuth\OAuthAccountService;
use App\Ext\OAuth\OAuthIdentity;
use App\Ext\TwoFactor\TwoFactorService;
use App\Models\UserOAuth;
use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TwoFactorLoginTest extends TwoFactorTestCase
{
    private function login(string $email, string $password = 'password123')
    {
        return $this->postJson('/api/v1/passport/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function testLoginWithout2faIsUnchanged()
    {
        $user = $this->createUser(['email' => 'plain@example.com']);
        $res = $this->login('plain@example.com')->assertOk();
        $this->assertNotEmpty($res->json('data.auth_data'));
        $this->assertSame($user->token, $res->json('data.token'));
    }

    public function testLoginReturnsChallengeInsteadOfAuthData()
    {
        $user = $this->createUser(['email' => 'tfa@example.com']);
        [$secret, $codes] = $this->enrol($user);

        $res = $this->login('tfa@example.com')->assertStatus(400);
        $this->assertNull($res->json('data.auth_data'));
        $this->assertNull($res->json('data.token'));
        $this->assertTrue($res->json('data.two_factor_required'));
        $challenge = $res->json('data.challenge');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $challenge);
        $this->assertNotEmpty($res->json('message'));

        // wrong password never reaches the challenge
        $this->login('tfa@example.com', 'wrongpassword')->assertStatus(500)->assertJsonMissing(['two_factor_required' => true]);

        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(400)->assertJson(['reason' => 'invalid_code']);
        $res = $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->nextCode($user, $secret)])->assertOk();
        $authData = $res->json('data.auth_data');
        $this->assertNotEmpty($authData);
        $this->assertSame($user->token, $res->json('data.token'));
        $this->assertSame($user->id, AuthService::decryptAuthData($authData)['id']);
        $this->getJson('/api/v1/user/info', ['Authorization' => $authData])->assertOk();

        // a challenge works once
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $codes[0]])
            ->assertStatus(400)->assertJson(['reason' => 'expired']);
    }

    public function testRecoveryCodeCompletesLoginOnce()
    {
        $user = $this->createUser(['email' => 'rec@example.com']);
        [, $codes] = $this->enrol($user);
        $challenge = $this->login('rec@example.com')->json('data.challenge');
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $codes[5]])->assertOk();
        $challenge = $this->login('rec@example.com')->json('data.challenge');
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $codes[5]])->assertStatus(400);
    }

    public function testChallengeExpiresAfterTooManyWrongCodes()
    {
        $user = $this->createUser(['email' => 'brute@example.com']);
        [$secret] = $this->enrol($user);
        $challenge = $this->login('brute@example.com')->json('data.challenge');
        for ($i = 0; $i < TwoFactorService::CHALLENGE_ATTEMPTS - 1; $i++) {
            $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => '000000'])->assertJson(['reason' => 'invalid_code']);
        }
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => '000000'])->assertJson(['reason' => 'expired']);
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->nextCode($user, $secret)])
            ->assertStatus(400)->assertJson(['reason' => 'expired']);
    }

    public function testInvalidChallengeInput()
    {
        $this->postJson('/api/v1/passport/auth/2fa/verify', [])->assertStatus(400);
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => str_repeat('a', 48), 'code' => '123456'])->assertJson(['reason' => 'expired']);
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => ['x'], 'code' => ['y']])->assertStatus(400);
    }

    public function testBannedUserCannotCompleteChallenge()
    {
        $user = $this->createUser(['email' => 'ban@example.com']);
        [$secret] = $this->enrol($user);
        $challenge = $this->login('ban@example.com')->json('data.challenge');
        $user->banned = 1;
        $user->save();
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->nextCode($user, $secret)])
            ->assertStatus(400)->assertJson(['reason' => 'banned']);
    }

    public function testToken2LoginBlockedWithoutCode()
    {
        $user = $this->createUser();
        [$secret] = $this->enrol($user);
        $code = md5('quick' . uniqid());
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), $user->id, 60);

        $res = $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $code)->assertStatus(400);
        $this->assertNull($res->json('data.auth_data'));
        $this->assertTrue($res->json('data.two_factor_required'));
        // the one-time login token is used up
        $this->assertNull(Cache::get(CacheKey::get('TEMP_TOKEN', $code)));
        $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $code)->assertStatus(500);

        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $res->json('data.challenge'), 'code' => $this->nextCode($user, $secret)])
            ->assertOk()->assertJsonStructure(['data' => ['token', 'is_admin', 'auth_data']]);
    }

    public function testToken2LoginWithout2faIsUnchanged()
    {
        $user = $this->createUser();
        $code = md5('quick' . uniqid());
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), $user->id, 60);
        $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $code)->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
    }

    public function testQuickLoginUrlOf2faUserAsksForCode()
    {
        $user = $this->createUser();
        [$secret] = $this->enrol($user);
        $url = $this->postJson('/api/v1/passport/auth/getQuickLoginUrl', [], $this->asUser($user))->assertOk()->json('data');
        preg_match('/verify=([a-f0-9]{32})/', $url, $m);
        $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $m[1])->assertStatus(400)->assertJson(['data' => ['two_factor_required' => true]]);
    }

    public function testOAuthLoginOf2faUserAsksForCode()
    {
        $user = $this->createUser();
        [$secret] = $this->enrol($user);
        UserOAuth::create([
            'user_id' => $user->id,
            'provider' => 'github',
            'provider_user_id' => '777',
        ]);
        $identity = new OAuthIdentity('github', '777', 'octo', null);
        $url = OAuthAccountService::completeLogin($identity, Request::create('/', 'GET'), ['redirect' => 'dashboard']);
        preg_match('/verify=([a-f0-9]{32})/', $url, $m);
        $this->assertNotEmpty($m);
        $res = $this->getJson('/api/v1/passport/auth/token2Login?verify=' . $m[1])->assertStatus(400);
        $this->assertNull($res->json('data.auth_data'));
        $this->postJson('/api/v1/passport/auth/2fa/verify', ['challenge' => $res->json('data.challenge'), 'code' => $this->nextCode($user, $secret)])->assertOk();
    }
}
