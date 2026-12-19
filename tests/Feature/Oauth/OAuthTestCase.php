<?php

namespace Tests\Feature\Oauth;

use App\Ext\OAuth\OAuthManager;
use App\Models\User;
use App\Models\UserOAuth;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\DatabaseTestCase;

abstract class OAuthTestCase extends DatabaseTestCase
{
    const BOT_TOKEN = '123456:TEST-bot-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.oauth_github_enable' => 1,
            'v2board.oauth_github_client_id' => 'gh-client',
            'v2board.oauth_github_client_secret' => 'gh-secret-value',
            'v2board.oauth_google_enable' => 1,
            'v2board.oauth_google_client_id' => 'gg-client',
            'v2board.oauth_google_client_secret' => 'gg-secret-value',
            'v2board.oauth_telegram_enable' => 1,
            'v2board.oauth_telegram_bot_username' => 'test_login_bot',
            'v2board.telegram_bot_token' => self::BOT_TOKEN,
            'v2board.oauth_auto_register' => 0,
            'v2board.oauth_link_by_email' => 0,
        ]);
    }

    /** Starts a login (or bind) flow; returns [state, nonce cookie, authorize Location]. */
    protected function startFlow(string $provider, array $query = []): array
    {
        $uri = '/api/v1/passport/oauth/' . $provider . '/redirect' . ($query ? '?' . http_build_query($query) : '');
        $response = $this->get($uri);
        $response->assertStatus(302);
        $location = $response->headers->get('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);
        $this->assertArrayHasKey('state', $params, 'expected a redirect to the provider, got ' . $location);
        $nonce = null;
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === OAuthManager::COOKIE) {
                $nonce = $cookie->getValue();
            }
        }
        $this->assertNotNull($nonce);
        return [$params['state'], $nonce, $location];
    }

    protected function oauthCallback(string $provider, ?string $state, ?string $nonce, array $extra = ['code' => 'the-code']): TestResponse
    {
        $query = array_merge($extra, $state === null ? [] : ['state' => $state]);
        $cookies = $nonce === null ? [] : [OAuthManager::COOKIE => $nonce];
        return $this->call('GET', '/api/v1/passport/oauth/' . $provider . '/callback?' . http_build_query($query), [], $cookies);
    }

    /** Parses the hash query of a frontend redirect like http://localhost/#/login?a=b */
    protected function hashQuery(TestResponse $response, string $expectedRoute): array
    {
        $response->assertStatus(302);
        $location = (string)$response->headers->get('Location');
        $prefix = 'http://localhost/#/' . $expectedRoute . '?';
        $this->assertStringStartsWith($prefix, $location, 'unexpected redirect ' . $location);
        parse_str(substr($location, strlen($prefix)), $query);
        return $query;
    }

    /** Http::fake() merges stubs (first match wins), so start from a fresh factory each time. */
    protected function fakeHttp(array $stubs = []): void
    {
        Http::swap(new HttpFactory());
        Http::fake($stubs);
    }

    protected function fakeGithub(int $id = 1001, string $login = 'octocat', array $emails = null): void
    {
        $emails = $emails ?? [['email' => 'octo@example.com', 'primary' => true, 'verified' => true]];
        $this->fakeHttp([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_token', 'token_type' => 'bearer']),
            'api.github.com/user/emails' => Http::response($emails),
            'api.github.com/user' => Http::response(['id' => $id, 'login' => $login]),
        ]);
    }

    protected function fakeGoogle(string $sub = '1122334455', ?string $email = 'g@example.com', $verified = true): void
    {
        $this->fakeHttp([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.token', 'id_token' => 'x']),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(array_filter([
                'sub' => $sub, 'email' => $email, 'email_verified' => $verified, 'name' => 'G User',
            ], function ($v) { return $v !== null; })),
        ]);
    }

    protected function bind(User $user, string $provider, string $providerUserId): UserOAuth
    {
        return UserOAuth::create([
            'user_id' => $user->id,
            'provider' => $provider,
            'provider_user_id' => $providerUserId,
        ]);
    }

    /** Completes the frontend side: token2Login with the verify code. */
    protected function token2Login(string $verify): TestResponse
    {
        return $this->getJson('/api/v1/passport/auth/token2Login?verify=' . urlencode($verify));
    }

    /** Signs Telegram widget data like Telegram does. */
    protected function telegramPayload(array $fields, string $token = self::BOT_TOKEN): array
    {
        $fields = array_merge(['auth_date' => time()], $fields);
        $check = $fields;
        ksort($check);
        $lines = [];
        foreach ($check as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $lines), hash('sha256', $token, true));
        return $fields;
    }
}
