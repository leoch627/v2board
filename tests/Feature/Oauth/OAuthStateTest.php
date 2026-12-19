<?php

namespace Tests\Feature\Oauth;

use App\Ext\OAuth\OAuthManager;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

class OAuthStateTest extends OAuthTestCase
{
    public function testRedirectGoesToGithubWithStateAndHttpOnlyCookie()
    {
        $response = $this->get('/api/v1/passport/oauth/github/redirect?redirect=plan');
        $response->assertStatus(302);
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('gh-client', $q['client_id']);
        $this->assertSame('http://localhost/api/v1/passport/oauth/github/callback', $q['redirect_uri']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $q['state']);
        $this->assertStringNotContainsString('gh-secret-value', $location);

        $cookie = collect($response->headers->getCookies())->first(function ($c) {
            return $c->getName() === OAuthManager::COOKIE;
        });
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/api/v1/passport/oauth', $cookie->getPath());
        $this->assertNotSame($q['state'], $cookie->getValue());
    }

    public function testExistingNonceCookieIsReusedForParallelFlows()
    {
        [$state1, $nonce] = $this->startFlow('github');
        $response = $this->call('GET', '/api/v1/passport/oauth/github/redirect', [], [OAuthManager::COOKIE => $nonce]);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $q);
        $state2 = $q['state'];
        $this->assertNotSame($state1, $state2);
        $user = $this->createUser();
        $this->bind($user, 'github', '1001');
        $this->fakeGithub();
        // both states work with the same browser cookie
        $this->assertArrayHasKey('verify', $this->hashQuery($this->oauthCallback('github', $state1, $nonce), 'login'));
        $this->assertArrayHasKey('verify', $this->hashQuery($this->oauthCallback('github', $state2, $nonce), 'login'));
    }

    public function testGoogleRedirectUsesPkceAndCallbackSendsVerifier()
    {
        [$state, $nonce, $location] = $this->startFlow('google');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('code', $q['response_type']);
        $challenge = $q['code_challenge'];

        $user = $this->createUser();
        $this->bind($user, 'google', '1122334455');
        $this->fakeGoogle();
        $query = $this->hashQuery($this->oauthCallback('google', $state, $nonce), 'login');
        $this->assertArrayHasKey('verify', $query);
        Http::assertSent(function (HttpRequest $request) use ($challenge) {
            if ($request->url() !== 'https://oauth2.googleapis.com/token') return false;
            $verifier = $request['code_verifier'];
            $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            return $computed === $challenge
                && $request['client_secret'] === 'gg-secret-value'
                && $request['redirect_uri'] === 'http://localhost/api/v1/passport/oauth/google/callback';
        });
    }

    public function testDisabledProviderRedirectsWithError()
    {
        config(['v2board.oauth_github_enable' => 0]);
        $query = $this->hashQuery($this->get('/api/v1/passport/oauth/github/redirect'), 'login');
        $this->assertSame('disabled', $query['oauth_error']);
    }

    public function testUnconfiguredProviderIsDisabled()
    {
        config(['v2board.oauth_google_client_secret' => '']);
        $query = $this->hashQuery($this->get('/api/v1/passport/oauth/google/redirect'), 'login');
        $this->assertSame('disabled', $query['oauth_error']);
    }

    public function testUnknownProviderIsNotRouted()
    {
        $this->get('/api/v1/passport/oauth/facebook/redirect')->assertStatus(404);
        $this->get('/api/v1/passport/oauth/telegram/redirect')->assertStatus(404);
    }

    public function testMissingStateIsRejected()
    {
        Http::fake();
        $query = $this->hashQuery($this->oauthCallback('github', null, 'abc'), 'login');
        $this->assertSame('state', $query['oauth_error']);
        Http::assertNothingSent();
    }

    public function testForgedStateIsRejected()
    {
        Http::fake();
        $this->startFlow('github');
        $query = $this->hashQuery($this->oauthCallback('github', str_repeat('a', 64), str_repeat('b', 64)), 'login');
        $this->assertSame('state', $query['oauth_error']);
        Http::assertNothingSent();
    }

    public function testStateArrayInputIsRejected()
    {
        Http::fake();
        $response = $this->call('GET', '/api/v1/passport/oauth/github/callback?code=x&state[]=1');
        $this->assertSame('state', $this->hashQuery($response, 'login')['oauth_error']);
    }

    public function testStateWithoutBrowserCookieIsRejected()
    {
        Http::fake();
        [$state] = $this->startFlow('github');
        $query = $this->hashQuery($this->oauthCallback('github', $state, null), 'login');
        $this->assertSame('state', $query['oauth_error']);
        Http::assertNothingSent();
    }

    public function testStateWithOtherBrowsersCookieIsRejected()
    {
        Http::fake();
        [$state] = $this->startFlow('github');
        $query = $this->hashQuery($this->oauthCallback('github', $state, str_repeat('c', 64)), 'login');
        $this->assertSame('state', $query['oauth_error']);
        Http::assertNothingSent();
    }

    public function testStateIsSingleUse()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '1001');
        $this->fakeGithub();
        [$state, $nonce] = $this->startFlow('github');
        $this->assertArrayHasKey('verify', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login'));
        $this->assertSame('state', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login')['oauth_error']);
    }

    public function testExpiredStateIsRejected()
    {
        Http::fake();
        [$state, $nonce] = $this->startFlow('github');
        $this->travel(11)->minutes();
        $this->assertSame('state', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login')['oauth_error']);
        Http::assertNothingSent();
    }

    public function testStateOfOtherProviderIsRejected()
    {
        Http::fake();
        [$state, $nonce] = $this->startFlow('github');
        $this->assertSame('state', $this->hashQuery($this->oauthCallback('google', $state, $nonce), 'login')['oauth_error']);
        Http::assertNothingSent();
    }

    public function testDeniedAuthorizationConsumesStateWithoutProviderCalls()
    {
        Http::fake();
        [$state, $nonce] = $this->startFlow('github');
        $response = $this->oauthCallback('github', $state, $nonce, ['error' => 'access_denied']);
        $this->assertSame('denied', $this->hashQuery($response, 'login')['oauth_error']);
        Http::assertNothingSent();
    }

    public function testRedirectParameterIsSanitized()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '1001');
        $this->fakeGithub();
        [$state, $nonce] = $this->startFlow('github', ['redirect' => '//evil.example/x']);
        $this->assertSame('dashboard', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login')['redirect']);
        [$state, $nonce] = $this->startFlow('github', ['redirect' => 'plan']);
        $this->assertSame('plan', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login')['redirect']);
    }

    public function testRedirectHopsToCallbackHostFirst()
    {
        config(['v2board.oauth_callback_base' => 'https://panel.example.org']);
        $response = $this->get('/api/v1/passport/oauth/github/redirect?redirect=plan');
        $response->assertStatus(302);
        $this->assertSame('https://panel.example.org/api/v1/passport/oauth/github/redirect?redirect=plan', $response->headers->get('Location'));
        $this->assertEmpty($response->headers->getCookies());
    }

    public function testRedirectEndpointIsRateLimited()
    {
        for ($i = 0; $i < 30; $i++) {
            $this->get('/api/v1/passport/oauth/github/redirect')->assertStatus(302);
        }
        $query = $this->hashQuery($this->get('/api/v1/passport/oauth/github/redirect'), 'login');
        $this->assertSame('rate_limit', $query['oauth_error']);
    }
}
