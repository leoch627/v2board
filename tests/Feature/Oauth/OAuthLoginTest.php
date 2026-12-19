<?php

namespace Tests\Feature\Oauth;

use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserOAuth;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class OAuthLoginTest extends OAuthTestCase
{
    private function githubLogin(array $query = []): array
    {
        [$state, $nonce] = $this->startFlow('github', $query);
        return $this->hashQuery($this->oauthCallback('github', $state, $nonce), 'login');
    }

    public function testLoginViaBindingProducesWorkingVerifyCode()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '1001');
        $this->fakeGithub(1001, 'octo-renamed');

        $query = $this->githubLogin();
        $this->assertSame('dashboard', $query['redirect']);
        $this->assertArrayNotHasKey('oauth_error', $query);

        $auth = $this->token2Login($query['verify'])->assertOk()->json('data.auth_data');
        $this->assertIsString($auth);
        $this->getJson('/api/v1/user/info', ['Authorization' => $auth])
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);
        // the code is single use
        $this->token2Login($query['verify'])->assertStatus(500);
        // provider username refreshed
        $this->assertSame('octo-renamed', UserOAuth::where('user_id', $user->id)->value('provider_username'));
    }

    public function testUnboundIdentityIsRejectedByDefault()
    {
        $this->createUser(['email' => 'octo@example.com']);
        $this->fakeGithub();
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
        $this->assertSame(0, UserOAuth::count());
    }

    public function testBannedUserIsRejected()
    {
        $user = $this->createUser(['banned' => 1]);
        $this->bind($user, 'github', '1001');
        $this->fakeGithub();
        $query = $this->githubLogin();
        $this->assertSame('banned', $query['oauth_error']);
        $this->assertArrayNotHasKey('verify', $query);
    }

    public function testProviderErrorIsReported()
    {
        $this->fakeHttp([
            'github.com/login/oauth/access_token' => Http::response(['error' => 'bad_verification_code']),
        ]);
        $this->assertSame('provider', $this->githubLogin()['oauth_error']);
    }

    public function testProviderHttpFailureIsReported()
    {
        $this->fakeHttp([
            'github.com/login/oauth/access_token' => Http::response('oops', 500),
        ]);
        $this->assertSame('provider', $this->githubLogin()['oauth_error']);
    }

    public function testMalformedProviderPayloadIsRejected()
    {
        foreach ([['id' => ['1001']], ['id' => 'abc'], ['id' => -5], ['login' => 'x'], ['id' => 1.5]] as $payload) {
            $this->fakeHttp([
                'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_token']),
                'api.github.com/user' => Http::response($payload),
            ]);
            $this->assertSame('invalid', $this->githubLogin()['oauth_error'], json_encode($payload));
        }
        $this->fakeHttp([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => ['nested']]),
        ]);
        $this->assertSame('provider', $this->githubLogin()['oauth_error']);
        $this->fakeHttp([
            'github.com/login/oauth/access_token' => Http::response([['access_token' => 'x']]),
        ]);
        $this->assertSame('invalid', $this->githubLogin()['oauth_error']);
    }

    public function testCodeMustBeAString()
    {
        Http::fake();
        [$state, $nonce] = $this->startFlow('github');
        $response = $this->oauthCallback('github', $state, $nonce, ['code' => ['a', 'b']]);
        $this->assertSame('invalid', $this->hashQuery($response, 'login')['oauth_error']);
        Http::assertNothingSent();
    }

    // ---- link by email -------------------------------------------------------

    public function testLinkByEmailLinksVerifiedPrimaryEmail()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $user = $this->createUser(['email' => 'octo@example.com']);
        $this->fakeGithub(1001, 'octocat', [
            ['email' => 'other@example.com', 'primary' => false, 'verified' => true],
            ['email' => 'Octo@Example.com', 'primary' => true, 'verified' => true],
        ]);
        $query = $this->githubLogin();
        $this->token2Login($query['verify'])->assertOk();
        $binding = UserOAuth::where('provider', 'github')->where('provider_user_id', '1001')->first();
        $this->assertSame($user->id, $binding->user_id);
        $this->assertSame('octo@example.com', $binding->provider_email);
    }

    public function testLinkByEmailRequiresVerifiedEmail()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $this->createUser(['email' => 'octo@example.com']);
        $this->fakeGithub(1001, 'octocat', [
            ['email' => 'octo@example.com', 'primary' => true, 'verified' => false],
        ]);
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);

        // a verified but non-primary address is not used either
        $this->fakeGithub(1001, 'octocat', [
            ['email' => 'octo@example.com', 'primary' => false, 'verified' => true],
            ['email' => 'x@example.com', 'primary' => true, 'verified' => 'true'],
        ]);
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
        $this->assertSame(0, UserOAuth::count());
    }

    public function testLinkByEmailWithGoogleRequiresEmailVerifiedFlag()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $user = $this->createUser(['email' => 'g@example.com']);
        $this->fakeGoogle('555', 'g@example.com', false);
        [$state, $nonce] = $this->startFlow('google');
        $this->assertSame('not_bound', $this->hashQuery($this->oauthCallback('google', $state, $nonce), 'login')['oauth_error']);

        $this->fakeGoogle('555', 'g@example.com', true);
        [$state, $nonce] = $this->startFlow('google');
        $query = $this->hashQuery($this->oauthCallback('google', $state, $nonce), 'login');
        $this->token2Login($query['verify'])->assertOk();
        $this->assertSame($user->id, UserOAuth::where('provider', 'google')->value('user_id'));
    }

    public function testLinkByEmailIsNotFooledByCollation()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $this->createUser(['email' => 'octó@example.com']);
        $this->fakeGithub(1001, 'octocat', [['email' => 'octo@example.com', 'primary' => true, 'verified' => true]]);
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
    }

    public function testLinkByEmailOffDoesNotLink()
    {
        $this->createUser(['email' => 'octo@example.com']);
        $this->fakeGithub();
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
    }

    public function testLinkByEmailRefusesBannedAccount()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $this->createUser(['email' => 'octo@example.com', 'banned' => 1]);
        $this->fakeGithub();
        $this->assertSame('banned', $this->githubLogin()['oauth_error']);
        $this->assertSame(0, UserOAuth::count());
    }

    public function testLinkByEmailRefusesWhenAccountHasOtherIdentityOfProvider()
    {
        config(['v2board.oauth_link_by_email' => 1]);
        $user = $this->createUser(['email' => 'octo@example.com']);
        $this->bind($user, 'github', '999');
        $this->fakeGithub(1001);
        $this->assertSame('exists', $this->githubLogin()['oauth_error']);
    }

    // ---- auto register --------------------------------------------------------

    public function testAutoRegisterOffRejects()
    {
        $this->fakeGithub();
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
        $this->assertNull(User::where('email', 'octo@example.com')->first());
    }

    public function testAutoRegisterCreatesAccountAndBinding()
    {
        config(['v2board.oauth_auto_register' => 1]);
        $this->fakeGithub();
        $query = $this->githubLogin();
        $auth = $this->token2Login($query['verify'])->assertOk()->json('data.auth_data');
        $user = User::where('email', 'octo@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame($user->id, UserOAuth::where('provider', 'github')->where('provider_user_id', '1001')->value('user_id'));
        $this->getJson('/api/v1/user/info', ['Authorization' => $auth])->assertJsonPath('data.email', 'octo@example.com');
        // the random password is not empty / guessable
        $this->assertFalse(password_verify('', $user->password));
    }

    public function testAutoRegisterAppliesTryOutPlan()
    {
        $plan = new Plan();
        $plan->group_id = 1;
        $plan->transfer_enable = 10;
        $plan->name = 'trial';
        $plan->content = '';
        $plan->show = 0;
        $plan->renew = 0;
        $plan->sort = 1;
        $plan->save();
        config(['v2board.oauth_auto_register' => 1, 'v2board.try_out_plan_id' => $plan->id, 'v2board.try_out_hour' => 2]);
        $this->fakeGithub();
        $this->githubLogin();
        $user = User::where('email', 'octo@example.com')->first();
        $this->assertSame($plan->id, (int)$user->plan_id);
        $this->assertSame(10 * 1073741824, (int)$user->transfer_enable);
        $this->assertGreaterThan(time() + 7000, (int)$user->expired_at);
    }

    public function testAutoRegisterRespectsStopRegister()
    {
        config(['v2board.oauth_auto_register' => 1, 'v2board.stop_register' => 1]);
        $this->fakeGithub();
        $this->assertSame('register_closed', $this->githubLogin()['oauth_error']);
        $this->assertNull(User::where('email', 'octo@example.com')->first());
    }

    public function testAutoRegisterRequiresVerifiedEmail()
    {
        config(['v2board.oauth_auto_register' => 1]);
        $this->fakeGithub(1001, 'octocat', [['email' => 'octo@example.com', 'primary' => true, 'verified' => false]]);
        $this->assertSame('no_email', $this->githubLogin()['oauth_error']);
    }

    public function testAutoRegisterDoesNotTakeOverExistingEmail()
    {
        config(['v2board.oauth_auto_register' => 1]);
        $this->createUser(['email' => 'octo@example.com']);
        $this->fakeGithub();
        $this->assertSame('email_exists', $this->githubLogin()['oauth_error']);
        $this->assertSame(0, UserOAuth::count());
    }

    public function testAutoRegisterRespectsEmailWhitelistAndGmailAlias()
    {
        config(['v2board.oauth_auto_register' => 1, 'v2board.email_whitelist_enable' => 1, 'v2board.email_whitelist_suffix' => 'gmail.com']);
        $this->fakeGithub();
        $this->assertSame('email_not_allowed', $this->githubLogin()['oauth_error']);

        config(['v2board.email_whitelist_enable' => 0, 'v2board.email_gmail_limit_enable' => 1]);
        $this->fakeGithub(1001, 'octocat', [['email' => 'o.cto@example.com', 'primary' => true, 'verified' => true]]);
        $this->assertSame('email_not_allowed', $this->githubLogin()['oauth_error']);
    }

    public function testAutoRegisterRespectsInviteForce()
    {
        config(['v2board.oauth_auto_register' => 1, 'v2board.invite_force' => 1]);
        $this->fakeGithub();
        $this->assertSame('invite_required', $this->githubLogin()['oauth_error']);
        $this->assertSame('invite_invalid', $this->githubLogin(['invite_code' => 'NOPE1234'])['oauth_error']);

        $inviter = $this->createUser();
        $invite = new InviteCode();
        $invite->user_id = $inviter->id;
        $invite->code = 'ABCD1234';
        $invite->status = 0;
        $invite->save();
        $query = $this->githubLogin(['invite_code' => 'ABCD1234']);
        $this->assertArrayHasKey('verify', $query);
        $user = User::where('email', 'octo@example.com')->first();
        $this->assertSame($inviter->id, (int)$user->invite_user_id);
        $this->assertSame(1, (int)InviteCode::find($invite->id)->status);
    }

    public function testAutoRegisterRespectsIpLimit()
    {
        config(['v2board.oauth_auto_register' => 1, 'v2board.register_limit_by_ip_enable' => 1, 'v2board.register_limit_count' => 1]);
        $this->fakeGithub(1001, 'a', [['email' => 'a@example.com', 'primary' => true, 'verified' => true]]);
        $this->assertArrayHasKey('verify', $this->githubLogin());
        $this->assertSame(1, (int)Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', '127.0.0.1')));
        $this->fakeGithub(1002, 'b', [['email' => 'b@example.com', 'primary' => true, 'verified' => true]]);
        $this->assertSame('register_limit', $this->githubLogin()['oauth_error']);
    }

    public function testStaleBindingOfDeletedUserIsIgnored()
    {
        $user = $this->createUser();
        $binding = $this->bind($user, 'github', '1001');
        // simulate a binding left behind from an older account with the same id
        UserOAuth::where('id', $binding->id)->update(['created_at' => $user->getRawOriginal('created_at') - 100]);
        $this->fakeGithub();
        $this->assertSame('not_bound', $this->githubLogin()['oauth_error']);
        $this->assertNull(UserOAuth::find($binding->id));
    }

    public function testDeletingUserRemovesBindings()
    {
        $user = $this->createUser();
        $this->bind($user, 'github', '1001');
        $user->delete();
        $this->assertSame(0, UserOAuth::where('user_id', $user->id)->count());
    }
}
