<?php

namespace Tests\Feature\Oauth;

use App\Ext\OAuth\OAuthManager;
use App\Models\User;
use App\Models\UserOAuth;
use Illuminate\Support\Facades\Http;

class OAuthBindTest extends OAuthTestCase
{
    /** Requests a bind URL as $user and walks it up to the provider. Returns [state, nonce]. */
    private function startBind(User $user, string $provider = 'github'): array
    {
        $url = $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => $provider], $this->asUser($user))
            ->assertOk()
            ->json('data.url');
        $this->assertStringStartsWith('http://localhost/api/v1/passport/oauth/' . $provider . '/redirect?bind_ticket=', $url);
        $path = substr($url, strlen('http://localhost'));
        $response = $this->get($path);
        $response->assertStatus(302);
        parse_str((string)parse_url($response->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->assertArrayHasKey('state', $q, (string)$response->headers->get('Location'));
        $nonce = collect($response->headers->getCookies())->first(function ($c) {
            return $c->getName() === OAuthManager::COOKIE;
        })->getValue();
        return [$q['state'], $nonce, $path];
    }

    public function testBindFlowAttachesIdentityToCurrentUser()
    {
        $user = $this->createUser();
        [$state, $nonce] = $this->startBind($user);
        $this->fakeGithub(4242, 'me-on-gh');
        $query = $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'dashboard');
        $this->assertSame(['oauth_bind' => 'ok', 'provider' => 'github'], $query);
        $binding = UserOAuth::where('user_id', $user->id)->where('provider', 'github')->first();
        $this->assertSame('4242', $binding->provider_user_id);
        $this->assertSame('me-on-gh', $binding->provider_username);

        // the binding now allows login
        $login = $this->startFlow('github');
        $query = $this->hashQuery($this->oauthCallback('github', $login[0], $login[1]), 'login');
        $this->token2Login($query['verify'])->assertOk();
    }

    public function testBindTicketIsSingleUseAndProviderBound()
    {
        $user = $this->createUser();
        [, , $path] = $this->startBind($user);
        $query = $this->hashQuery($this->get($path), 'dashboard');
        $this->assertSame(['oauth_bind' => 'fail', 'provider' => 'github', 'reason' => 'state'], $query);

        $url = $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => 'github'], $this->asUser($user))->json('data.url');
        $googlePath = str_replace('/github/', '/google/', substr($url, strlen('http://localhost')));
        $this->assertSame('state', $this->hashQuery($this->get($googlePath), 'dashboard')['reason']);
    }

    public function testForgedBindTicketIsRejected()
    {
        $query = $this->hashQuery($this->get('/api/v1/passport/oauth/github/redirect?bind_ticket=' . str_repeat('a', 64)), 'dashboard');
        $this->assertSame('fail', $query['oauth_bind']);
        $this->assertSame('state', $query['reason']);
        $query = $this->hashQuery($this->get('/api/v1/passport/oauth/github/redirect?bind_ticket[]=x'), 'dashboard');
        $this->assertSame('state', $query['reason']);
    }

    public function testBindRejectsIdentityOfAnotherAccount()
    {
        $other = $this->createUser();
        $this->bind($other, 'github', '4242');
        $user = $this->createUser();
        [$state, $nonce] = $this->startBind($user);
        $this->fakeGithub(4242);
        $query = $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'dashboard');
        $this->assertSame(['oauth_bind' => 'fail', 'provider' => 'github', 'reason' => 'taken'], $query);
        $this->assertSame($other->id, UserOAuth::where('provider_user_id', '4242')->value('user_id'));
        $this->assertSame(0, UserOAuth::where('user_id', $user->id)->count());
    }

    public function testBindRejectsSecondIdentityOfSameProvider()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '1');
        [$state, $nonce] = $this->startBind($user);
        $this->fakeGithub(4242);
        $query = $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'dashboard');
        $this->assertSame('exists', $query['reason']);
    }

    public function testRebindingSameIdentityIsIdempotent()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '4242');
        [$state, $nonce] = $this->startBind($user);
        $this->fakeGithub(4242);
        $this->assertSame('ok', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'dashboard')['oauth_bind']);
        $this->assertSame(1, UserOAuth::where('user_id', $user->id)->count());
    }

    public function testBindUrlRequiresAuthAndEnabledProvider()
    {
        $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => 'github'])->assertStatus(403);
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => 'telegram'], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'disabled');
        $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => ['github']], $this->asUser($user))
            ->assertStatus(400);
        config(['v2board.oauth_github_enable' => 0]);
        $this->postJson('/api/v1/user/ext/oauth/bind_url', ['provider' => 'github'], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'disabled');
    }

    public function testBindingsListShowsOnlyOwnBindings()
    {
        $user = $this->createUser(['telegram_id' => 777]);
        $this->bind($user, 'github', '4242');
        $other = $this->createUser();
        $this->bind($other, 'google', '999');
        $data = $this->getJson('/api/v1/user/ext/oauth/bindings', $this->asUser($user))->assertOk()->json('data');
        $byProvider = collect($data)->keyBy('provider');
        $this->assertTrue($byProvider['github']['bound']);
        $this->assertFalse($byProvider['google']['bound']);
        $this->assertTrue($byProvider['telegram']['bound']);
        $this->assertSame('telegram_bot', $byProvider['telegram']['source']);
        $this->assertStringNotContainsString('999', json_encode($data));
        $this->getJson('/api/v1/user/ext/oauth/bindings')->assertStatus(403);
    }

    public function testBindingsListHidesDisabledUnboundProviders()
    {
        config(['v2board.oauth_google_enable' => 0]);
        $user = $this->createUser();
        $providers = collect($this->getJson('/api/v1/user/ext/oauth/bindings', $this->asUser($user))->json('data'))->pluck('provider')->all();
        $this->assertSame(['github', 'telegram'], $providers);
    }

    public function testUnbindRemovesOnlyOwnBinding()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '4242');
        $other = $this->createUser();
        $this->bind($other, 'github', '5555');
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'github'], $this->asUser($user))
            ->assertOk()->assertJsonPath('data', true);
        $this->assertSame(0, UserOAuth::where('user_id', $user->id)->count());
        $this->assertSame(1, UserOAuth::where('user_id', $other->id)->count());
        // nothing left to unbind
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'github'], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'unbound');
        // unbinding works even when the provider was disabled meanwhile
        config(['v2board.oauth_github_enable' => 0]);
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'github'], $this->asUser($other))->assertOk();
    }

    public function testUnbindValidatesInput()
    {
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => ['github']], $this->asUser($user))->assertStatus(400);
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'facebook'], $this->asUser($user))->assertStatus(400);
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'github'])->assertStatus(403);
    }

    public function testUnbindTelegramAlsoClearsBotBinding()
    {
        $user = $this->createUser(['telegram_id' => 777]);
        $this->postJson('/api/v1/user/ext/oauth/unbind', ['provider' => 'telegram'], $this->asUser($user))->assertOk();
        $this->assertNull($user->fresh()->telegram_id);
    }

    public function testBindOfBannedUserFails()
    {
        $user = $this->createUser();
        [$state, $nonce] = $this->startBind($user);
        User::where('id', $user->id)->update(['banned' => 1]);
        $this->fakeGithub(4242);
        $this->assertSame('banned', $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'dashboard')['reason']);
        Http::assertSentCount(3);
    }
}
