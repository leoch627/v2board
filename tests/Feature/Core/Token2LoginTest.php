<?php

namespace Tests\Feature\Core;

use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

/** /passport/auth/token2Login parameter validation (upstream c53d767) and the one-time verify code. */
class Token2LoginTest extends CoreTestCase
{
    private function login(array $query)
    {
        return $this->getJson('/api/v1/passport/auth/token2Login?' . http_build_query($query));
    }

    public function testQuickLoginRoundTrip()
    {
        $user = $this->createUser();
        $response = $this->postJson('/api/v1/user/getQuickLoginUrl', [], $this->asUser($user));
        $response->assertOk();
        $this->assertMatchesRegularExpression('/verify=([a-f0-9]{32})&/', $response->json('data'));
        preg_match('/verify=([a-f0-9]{32})&/', $response->json('data'), $m);

        $login = $this->login(['verify' => $m[1]]);
        $login->assertOk();
        $this->assertNotEmpty($login->json('data.auth_data'));
        $this->assertStringNotContainsString($user->password, $login->getContent());

        // the code is single use
        $this->login(['verify' => $m[1]])->assertStatus(500);
    }

    public function testMalformedVerifyIsRejectedByValidation()
    {
        $valid = str_repeat('a', 32);
        Cache::put(CacheKey::get('TEMP_TOKEN', $valid), $this->createUser()->id, 60);
        foreach ([
            'short' => 'abc',
            'long' => $valid . 'a',
            'upper' => strtoupper($valid),
            'non hex' => str_repeat('g', 32),
            'inner space' => substr($valid, 0, 16) . ' ' . substr($valid, 16),
            'empty' => '',
        ] as $case => $verify) {
            $this->assertSame(422, $this->login(['verify' => $verify])->getStatusCode(), $case);
        }
        $this->login(['verify' => [$valid]])->assertStatus(422);
        $this->login(['token' => ['x']])->assertStatus(422);
        $this->login(['verify' => $valid, 'redirect' => ['x']])->assertStatus(422);
        // the real code was not consumed by any of the rejected attempts
        $this->assertTrue(Cache::has(CacheKey::get('TEMP_TOKEN', $valid)));
    }

    public function testUnknownCodeIsRejected()
    {
        $this->login(['verify' => str_repeat('b', 32)])->assertStatus(500);
    }

    public function testBannedUserCannotUseCode()
    {
        $code = str_repeat('c', 32);
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), $this->createUser(['banned' => 1])->id, 60);
        $this->login(['verify' => $code])->assertStatus(500);
    }

    public function testTokenRedirectsToFrontendLogin()
    {
        config(['v2board.app_url' => 'https://panel.example.test']);
        $this->expectOutputRegex('/Redirecting/'); // the controller calls ->send() itself
        $response = $this->get('/api/v1/passport/auth/token2Login?token=' . str_repeat('d', 32));
        $response->assertRedirect('https://panel.example.test/#/login?verify=' . str_repeat('d', 32) . '&redirect=dashboard');
    }
}
