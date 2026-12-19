<?php

namespace Tests\Feature\Auth;

use App\Ext\Captcha\CaptchaService;
use App\Utils\ExtConfig;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\DatabaseTestCase;

class CaptchaTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'v2board.recaptcha_enable' => 0,
            'v2board.recaptcha_key' => null,
            'v2board.recaptcha_site_key' => null,
            'v2board.captcha_provider' => null,
            'v2board.captcha_site_key' => null,
            'v2board.captcha_secret_key' => null,
            'v2board.captcha_scene_register' => null,
            'v2board.captcha_scene_email_verify' => null,
            'v2board.captcha_scene_login' => null,
            'v2board.captcha_scene_forget' => null,
            'v2board.password_limit_enable' => 0,
            'v2board.email_verify' => 0,
            'v2board.register_limit_by_ip_enable' => 0,
            'v2board.two_factor_admin_force' => 0,
        ]);
        // sendEmailVerify is rate limited per IP; use a fresh one per test
        $this->withServerVariables(['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)]);
    }

    /** Http::fake() stacks stubs (first match wins), so start from a fresh factory each time. */
    private function freshHttp(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
    }

    private function fakeProvider(bool $success)
    {
        $this->freshHttp();
        Http::fake([
            'www.google.com/recaptcha/*' => Http::response(['success' => $success]),
            'challenges.cloudflare.com/*' => Http::response(['success' => $success]),
            'api.hcaptcha.com/*' => Http::response(['success' => $success]),
            '*' => Http::response('unexpected', 500),
        ]);
    }

    private function register(array $extra = [])
    {
        return $this->postJson('/api/v1/passport/auth/register', array_merge([
            'email' => 'reg' . uniqid() . '@example.com',
            'password' => 'password123',
        ], $extra));
    }

    public function testLegacyRecaptchaBehaviourIsKept()
    {
        config(['v2board.recaptcha_enable' => 1, 'v2board.recaptcha_key' => 'legacy-secret', 'v2board.recaptcha_site_key' => 'legacy-site']);
        $this->fakeProvider(false);
        $this->register(['recaptcha_data' => 'tok'])->assertStatus(500)->assertJson(['message' => __('Invalid code is incorrect')]);
        $this->register()->assertStatus(500);

        $this->fakeProvider(true);
        $this->register(['recaptcha_data' => 'good-token'])->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
        Http::assertSent(function (HttpRequest $r) {
            return $r->url() === 'https://www.google.com/recaptcha/api/siteverify'
                && $r['secret'] === 'legacy-secret'
                && $r['response'] === 'good-token';
        });

        // send email code is covered too, as before
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'mail' . uniqid() . '@example.com'])->assertStatus(500);
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'mail' . uniqid() . '@example.com', 'recaptcha_data' => 'x'])->assertOk();

        // the bundle keeps drawing reCAPTCHA with the legacy site key
        $cfg = $this->getJson('/api/v1/guest/comm/config')->assertOk()->json('data');
        $this->assertSame(1, $cfg['is_recaptcha']);
        $this->assertSame('legacy-site', $cfg['recaptcha_site_key']);
    }

    public function testNoCaptchaByDefault()
    {
        Http::fake(['*' => Http::response(['success' => false])]);
        $this->register()->assertOk();
        $user = $this->createUser(['email' => 'nocap@example.com']);
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'nocap@example.com', 'password' => 'password123'])->assertOk();
        Http::assertNothingSent();
        $this->assertSame(0, $this->getJson('/api/v1/guest/comm/config')->json('data.is_recaptcha'));
    }

    public function testTurnstile()
    {
        config([
            'v2board.captcha_provider' => 'turnstile',
            'v2board.captcha_site_key' => '0x4AAA-site',
            'v2board.captcha_secret_key' => '0x4AAA-secret',
            'v2board.captcha_scene_register' => 1,
        ]);
        $this->fakeProvider(false);
        $this->register(['captcha_data' => 'bad'])->assertStatus(500);
        $this->fakeProvider(true);
        $this->register(['captcha_data' => 'ts-token'])->assertOk();
        Http::assertSent(function (HttpRequest $r) {
            return $r->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && $r['secret'] === '0x4AAA-secret'
                && $r['response'] === 'ts-token'
                && !empty($r['remoteip'])
                && $r->isForm();
        });
        // the core bundle must not draw reCAPTCHA for other providers
        $this->assertSame(0, $this->getJson('/api/v1/guest/comm/config')->json('data.is_recaptcha'));
    }

    public function testHcaptcha()
    {
        config([
            'v2board.captcha_provider' => 'hcaptcha',
            'v2board.captcha_site_key' => 'hc-site',
            'v2board.captcha_secret_key' => 'hc-secret',
            'v2board.captcha_scene_login' => 1,
        ]);
        $this->createUser(['email' => 'hc@example.com']);
        $this->fakeProvider(false);
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'hc@example.com', 'password' => 'password123', 'captcha_data' => 'x'])
            ->assertStatus(500)->assertJson(['message' => __('Invalid code is incorrect')]);
        $this->fakeProvider(true);
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'hc@example.com', 'password' => 'password123', 'captcha_data' => 'hc-token'])
            ->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
        Http::assertSent(function (HttpRequest $r) {
            return $r->url() === 'https://api.hcaptcha.com/siteverify'
                && $r['secret'] === 'hc-secret'
                && $r['sitekey'] === 'hc-site'
                && $r['response'] === 'hc-token';
        });
    }

    public function testRecaptchaWithNewSettingsOnLoginScene()
    {
        config([
            'v2board.captcha_provider' => 'recaptcha',
            'v2board.captcha_site_key' => 'new-site',
            'v2board.captcha_secret_key' => 'new-secret',
            'v2board.captcha_scene_login' => 1,
        ]);
        $this->createUser(['email' => 'rc@example.com']);
        $this->fakeProvider(true);
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'rc@example.com', 'password' => 'password123'])->assertStatus(500);
        $this->postJson('/api/v1/passport/auth/login', ['email' => 'rc@example.com', 'password' => 'password123', 'captcha_data' => 't'])->assertOk();
        Http::assertSent(function (HttpRequest $r) {
            return str_starts_with($r->url(), 'https://www.google.com/recaptcha/') && $r['secret'] === 'new-secret';
        });
        // login only: register is not protected and the bundle draws nothing
        $this->register()->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/guest/comm/config')->json('data.is_recaptcha'));
    }

    public function testForgetScene()
    {
        config([
            'v2board.captcha_provider' => 'turnstile',
            'v2board.captcha_site_key' => 's',
            'v2board.captcha_secret_key' => 'k',
            'v2board.captcha_scene_forget' => 1,
        ]);
        $this->fakeProvider(false);
        $payload = ['email' => 'forget' . uniqid() . '@example.com', 'email_code' => '123456', 'password' => 'password123'];
        $this->postJson('/api/v1/passport/auth/forget', $payload + ['captcha_data' => 'x'])->assertStatus(500)->assertJson(['message' => __('Invalid code is incorrect')]);
        $this->fakeProvider(true);
        // captcha passes, the (wrong) email code is checked next
        $this->postJson('/api/v1/passport/auth/forget', $payload + ['captcha_data' => 'x'])->assertStatus(500)->assertJson(['message' => __('Incorrect email verification code')]);
    }

    public function testEmailVerifyScene()
    {
        config([
            'v2board.captcha_provider' => 'hcaptcha',
            'v2board.captcha_site_key' => 's',
            'v2board.captcha_secret_key' => 'k',
            'v2board.captcha_scene_email_verify' => 1,
        ]);
        $this->fakeProvider(false);
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'ev' . uniqid() . '@example.com', 'captcha_data' => 'x'])->assertStatus(500);
        $this->fakeProvider(true);
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'ev' . uniqid() . '@example.com', 'captcha_data' => 'x'])->assertOk();
        // register is not a protected scene here
        $this->register()->assertOk();
    }

    public function testFailsClosedWithoutSecretOrOnNetworkError()
    {
        config(['v2board.captcha_provider' => 'turnstile', 'v2board.captcha_scene_register' => 1, 'v2board.captcha_site_key' => 's']);
        $this->fakeProvider(true);
        $this->register(['captcha_data' => 'x'])->assertStatus(500);
        Http::assertNothingSent();

        config(['v2board.captcha_secret_key' => 'k']);
        $this->freshHttp();
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('down');
        });
        $this->register(['captcha_data' => 'x'])->assertStatus(500);
        $this->freshHttp();
        Http::fake(['*' => Http::response('oops', 502)]);
        $this->register(['captcha_data' => 'x'])->assertStatus(500);
        $this->freshHttp();
        Http::fake(['*' => Http::response(['success' => 'true'])]);
        $this->register(['captcha_data' => 'x'])->assertStatus(500);
        $this->register(['captcha_data' => str_repeat('a', 5000)])->assertStatus(500);
    }

    public function testPublicConfigHasSiteKeyButNoSecret()
    {
        config([
            'v2board.captcha_provider' => 'turnstile',
            'v2board.captcha_site_key' => 'public-site',
            'v2board.captcha_secret_key' => 'very-secret',
            'v2board.captcha_scene_login' => 1,
        ]);
        foreach (['user', 'admin'] as $mode) {
            $cfg = ExtConfig::publicConfig($mode);
            $this->assertSame('turnstile', $cfg['captcha']['provider']);
            $this->assertSame('public-site', $cfg['captcha']['site_key']);
            $this->assertTrue($cfg['captcha']['scenes']['login']);
            $this->assertFalse($cfg['captcha']['scenes']['register']);
            $this->assertFalse($cfg['captcha']['bundle']);
            $this->assertStringNotContainsString('very-secret', json_encode($cfg));
        }
        $html = $this->get('/')->getContent();
        $this->assertStringNotContainsString('very-secret', $html);
    }

    public function testSceneDefaultsFollowLegacySwitch()
    {
        config(['v2board.recaptcha_enable' => 1]);
        $this->assertTrue(CaptchaService::sceneEnabled('register'));
        $this->assertTrue(CaptchaService::sceneEnabled('email_verify'));
        $this->assertFalse(CaptchaService::sceneEnabled('login'));
        $this->assertFalse(CaptchaService::sceneEnabled('forget'));
        config(['v2board.captcha_scene_register' => 0]);
        $this->assertFalse(CaptchaService::sceneEnabled('register'));
        $this->assertFalse(CaptchaService::sceneEnabled('nope'));
        config(['v2board.captcha_provider' => 'evil']);
        $this->assertSame('recaptcha', CaptchaService::provider());
    }

    public function testAdminSettingsValidateProvider()
    {
        try {
            \App\Utils\ExtSettings::save(['captcha_provider' => 'evil']);
            $this->fail('invalid provider accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('captcha_provider', $e->errors());
        }
    }
}
