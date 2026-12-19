<?php

namespace Tests\Feature\Oauth;

use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\TelegramAuth;
use App\Models\UserOAuth;

class OAuthTelegramTest extends OAuthTestCase
{
    private function verifyReason($payload, ?int $now = null): ?string
    {
        try {
            TelegramAuth::verify($payload, self::BOT_TOKEN, $now);
            return null;
        } catch (OAuthException $e) {
            return $e->reason();
        }
    }

    public function testValidWidgetDataIsAccepted()
    {
        $payload = $this->telegramPayload(['id' => 777000, 'first_name' => 'Tele', 'username' => 'tele_user', 'photo_url' => 'https://t.me/i/userpic/320/x.jpg']);
        $identity = TelegramAuth::verify(json_encode($payload), self::BOT_TOKEN);
        $this->assertSame('telegram', $identity->provider);
        $this->assertSame('777000', $identity->id);
        $this->assertSame('tele_user', $identity->username);
        $this->assertNull($identity->verifiedEmail);
    }

    public function testTamperedDataIsRejected()
    {
        $payload = $this->telegramPayload(['id' => 777000, 'first_name' => 'Tele']);
        $payload['id'] = 777001;
        $this->assertSame('invalid', $this->verifyReason(json_encode($payload)));

        $payload = $this->telegramPayload(['id' => 777000, 'first_name' => 'Tele']);
        $payload['extra'] = 'x';
        $this->assertSame('invalid', $this->verifyReason(json_encode($payload)));

        // signed with another bot's token
        $payload = $this->telegramPayload(['id' => 777000], '999:other');
        $this->assertSame('invalid', $this->verifyReason(json_encode($payload)));
    }

    public function testStaleOrFutureAuthDateIsRejected()
    {
        $payload = $this->telegramPayload(['id' => 777000, 'auth_date' => time() - 86400 - 60]);
        $this->assertSame('state', $this->verifyReason(json_encode($payload)));
        $payload = $this->telegramPayload(['id' => 777000, 'auth_date' => time() + 3600]);
        $this->assertSame('state', $this->verifyReason(json_encode($payload)));
        $payload = $this->telegramPayload(['id' => 777000, 'auth_date' => time() - 86000]);
        $this->assertNull($this->verifyReason(json_encode($payload)));
    }

    public function testReplayIsRejected()
    {
        $payload = json_encode($this->telegramPayload(['id' => 777000]));
        $this->assertNull($this->verifyReason($payload));
        $this->assertSame('state', $this->verifyReason($payload));
    }

    public function testMalformedPayloadsAreRejected()
    {
        foreach ([null, '', 'not json', '[]', json_encode(['id' => 1]), json_encode(['id' => [1], 'auth_date' => time(), 'hash' => str_repeat('a', 64)]),
                     json_encode(['id' => 1, 'auth_date' => time(), 'hash' => ['a']]), str_repeat('a', 5000)] as $payload) {
            $this->assertSame('invalid', $this->verifyReason($payload), var_export($payload, true));
        }
        // correctly signed but nonsense id
        $this->assertSame('invalid', $this->verifyReason(json_encode($this->telegramPayload(['id' => 'abc']))));
    }

    public function testLoginEndpointWithBindingReturnsVerifyUrl()
    {
        $user = $this->createUser();
        $this->bind($user, 'telegram', '777000');
        $payload = $this->telegramPayload(['id' => 777000, 'first_name' => 'Tele']);
        $url = $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload), 'redirect' => 'plan'])
            ->assertOk()->json('data.url');
        $this->assertStringStartsWith('http://localhost/#/login?verify=', $url);
        parse_str(parse_url($url, PHP_URL_FRAGMENT) ? explode('?', parse_url($url, PHP_URL_FRAGMENT), 2)[1] : '', $q);
        $this->assertSame('plan', $q['redirect']);
        $this->token2Login($q['verify'])->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
    }

    public function testLoginEndpointRejectsTamperedData()
    {
        $user = $this->createUser();
        $this->bind($user, 'telegram', '777000');
        $payload = $this->telegramPayload(['id' => 777001]);
        $payload['id'] = 777000;
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'invalid');
    }

    public function testLegacyBotBindingCanLogInWhenEnabled()
    {
        config(['v2board.oauth_telegram_legacy_login' => 1]);
        $user = $this->createUser(['telegram_id' => 777000]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $url = $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertOk()->json('data.url');
        $this->assertStringContainsString('verify=', $url);
    }

    public function testLegacyBotBindingCannotLogInByDefault()
    {
        $this->createUser(['telegram_id' => 777000]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'not_bound');
    }

    public function testAmbiguousLegacyBindingIsRejected()
    {
        config(['v2board.oauth_telegram_legacy_login' => 1]);
        $this->createUser(['telegram_id' => 777000]);
        $this->createUser(['telegram_id' => 777000]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'ambiguous');
    }

    public function testBannedTelegramUserIsRejected()
    {
        $user = $this->createUser(['banned' => 1]);
        $this->bind($user, 'telegram', '777000');
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'banned');
    }

    public function testTelegramLoginDisabled()
    {
        config(['v2board.oauth_telegram_enable' => 0]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'disabled');
        config(['v2board.oauth_telegram_enable' => 1, 'v2board.telegram_bot_token' => '']);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'disabled');
    }

    public function testTelegramNeverAutoRegisters()
    {
        config(['v2board.oauth_auto_register' => 1, 'v2board.oauth_link_by_email' => 1]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/passport/oauth/telegram/callback', ['tg_auth' => json_encode($payload)])
            ->assertStatus(400)->assertJsonPath('reason', 'no_email');
    }

    public function testBindTelegramForCurrentUser()
    {
        $user = $this->createUser();
        $payload = $this->telegramPayload(['id' => 777000, 'username' => 'tele_user']);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)], $this->asUser($user))
            ->assertOk()->assertJsonPath('data', true);
        $binding = UserOAuth::where('user_id', $user->id)->where('provider', 'telegram')->first();
        $this->assertSame('777000', $binding->provider_user_id);
        $this->assertSame('tele_user', $binding->provider_username);
    }

    public function testBindTelegramRequiresAuth()
    {
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)])->assertStatus(403);
        $this->assertSame(0, UserOAuth::count());
    }

    public function testBindTelegramRejectsIdentityBoundElsewhere()
    {
        $this->createUser(['telegram_id' => 777000]); // bot binding of another account
        $user = $this->createUser();
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'taken');

        $other = $this->createUser();
        $this->bind($other, 'telegram', '888000');
        $payload = $this->telegramPayload(['id' => 888000]);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'taken');
    }

    public function testBindTelegramRejectsDifferentBotBoundIdentity()
    {
        $user = $this->createUser(['telegram_id' => 111]);
        $payload = $this->telegramPayload(['id' => 777000]);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)], $this->asUser($user))
            ->assertStatus(400)->assertJsonPath('reason', 'exists');
        // the same identity as the bot binding is fine
        $payload = $this->telegramPayload(['id' => 111]);
        $this->postJson('/api/v1/user/ext/oauth/telegram/bind', ['tg_auth' => json_encode($payload)], $this->asUser($user))
            ->assertOk();
    }
}
