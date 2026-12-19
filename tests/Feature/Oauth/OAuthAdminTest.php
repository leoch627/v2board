<?php

namespace Tests\Feature\Oauth;

use App\Models\UserOAuth;
use Illuminate\Support\Facades\Http;

class OAuthAdminTest extends OAuthTestCase
{
    private function url(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }

    public function testEndpointsRequireAdmin()
    {
        $user = $this->createUser();
        $binding = $this->bind($user, 'github', '4242');
        $this->getJson($this->url('/ext/oauth/fetch'))->assertStatus(403);
        $this->getJson($this->url('/ext/oauth/fetch'), $this->asUser($user))->assertStatus(403);
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => $binding->id])->assertStatus(403);
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => $binding->id], $this->asUser($user))->assertStatus(403);
        $staff = $this->createUser(['is_staff' => 1]);
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => $binding->id], $this->asUser($staff))->assertStatus(403);
        $this->assertNotNull(UserOAuth::find($binding->id));
    }

    public function testAdminCanSearchByEmailAndUserId()
    {
        $admin = $this->createAdmin();
        $alice = $this->createUser(['email' => 'alice@example.com', 'telegram_id' => 555]);
        $bob = $this->createUser(['email' => 'bob@example.com']);
        $this->bind($alice, 'github', '1');
        $this->bind($alice, 'google', '2');
        $this->bind($bob, 'github', '3');

        $res = $this->getJson($this->url('/ext/oauth/fetch?keyword=alice'), $this->asUser($admin))->assertOk();
        $this->assertSame(2, $res->json('data.total'));
        $this->assertSame(['alice@example.com'], array_values(array_unique(array_column($res->json('data.list'), 'email'))));
        $this->assertSame([['user_id' => $alice->id, 'email' => 'alice@example.com', 'telegram_id' => '555']], $res->json('data.legacy'));

        $res = $this->getJson($this->url('/ext/oauth/fetch?keyword=' . $bob->id), $this->asUser($admin))->assertOk();
        $this->assertContains($bob->id, array_column($res->json('data.list'), 'user_id'));

        $res = $this->getJson($this->url('/ext/oauth/fetch?provider=google'), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('data.total'));

        // LIKE wildcards are escaped
        $res = $this->getJson($this->url('/ext/oauth/fetch?keyword=%25'), $this->asUser($admin))->assertOk();
        $this->assertSame(0, $res->json('data.total'));

        $this->getJson($this->url('/ext/oauth/fetch?keyword[]=x&current[]=1&pageSize=99999'), $this->asUser($admin))->assertOk();
    }

    public function testAdminCanRemoveBinding()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $binding = $this->bind($user, 'github', '4242');
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => $binding->id], $this->asUser($admin))->assertOk();
        $this->assertNull(UserOAuth::find($binding->id));
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => $binding->id], $this->asUser($admin))->assertStatus(404);
        $this->postJson($this->url('/ext/oauth/delete'), ['id' => [1]], $this->asUser($admin))->assertStatus(422);
        $this->postJson($this->url('/ext/oauth/delete'), [], $this->asUser($admin))->assertStatus(422);
    }

    public function testAdminCanRemoveBotBinding()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['telegram_id' => 555]);
        $this->postJson($this->url('/ext/oauth/delete'), ['user_id' => $user->id, 'legacy_telegram' => 1], $this->asUser($admin))->assertOk();
        $this->assertNull($user->fresh()->telegram_id);
    }

    public function testSettingsGroupIsRegistered()
    {
        $admin = $this->createAdmin();
        $groups = $this->getJson($this->url('/ext/settings/fetch'), $this->asUser($admin))->assertOk()->json('data');
        $group = collect($groups)->firstWhere('group', 'oauth');
        $this->assertNotNull($group);
        $this->assertSame('password', $group['fields']['oauth_github_client_secret']['type']);
        // secure default: bot bindings (which only need the subscription URL) must not log in
        $this->assertSame(0, $group['fields']['oauth_telegram_legacy_login']['value'] ? 1 : 0);
    }

    public function testSettingsValidation()
    {
        $admin = $this->createAdmin();
        $this->postJson($this->url('/ext/settings/save'), ['oauth_telegram_bot_username' => 'bad name<script>'], $this->asUser($admin))
            ->assertStatus(422);
        $this->postJson($this->url('/ext/settings/save'), ['oauth_callback_base' => 'javascript:alert(1)'], $this->asUser($admin))
            ->assertStatus(422);
        $this->postJson($this->url('/ext/settings/save'), ['oauth_telegram_bot_username' => '@my_bot', 'oauth_github_enable' => 1], $this->asUser($admin))
            ->assertOk();
        $this->assertSame(1, config('v2board.oauth_github_enable'));
    }

    public function testUserPagePublicConfigListsProvidersWithoutSecrets()
    {
        Http::fake();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('"oauth":{"providers":["github","google","telegram"],"telegram_bot":"test_login_bot","auto_register":false}', $html);
        $this->assertStringNotContainsString('gh-secret-value', $html);
        $this->assertStringNotContainsString('gg-secret-value', $html);
        $this->assertStringNotContainsString(self::BOT_TOKEN, $html);
        $this->assertStringContainsString('/assets/ext/user/20-oauth.js', $html);
    }

    public function testTelegramBotUsernameIsLookedUpAndCached()
    {
        config(['v2board.oauth_telegram_bot_username' => null, 'v2board.oauth_github_enable' => 0, 'v2board.oauth_google_enable' => 0]);
        $this->fakeHttp(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'looked_up_bot']])]);
        $this->assertStringContainsString('"oauth":{"providers":["telegram"],"telegram_bot":"looked_up_bot","auto_register":false}', $this->get('/')->getContent());
        $this->get('/');
        Http::assertSentCount(1);
    }

    public function testTelegramIsHiddenWhenBotUsernameUnknownOrUnsafe()
    {
        config(['v2board.oauth_telegram_bot_username' => null]);
        $this->fakeHttp(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => '</script><b>']])]);
        $html = $this->get('/')->getContent();
        $this->assertStringContainsString('"oauth":{"providers":["github","google"],"telegram_bot":null,"auto_register":false}', $html);
        $this->assertStringNotContainsString('</script><b>', $html);
    }
}
