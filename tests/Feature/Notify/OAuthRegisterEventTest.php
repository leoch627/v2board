<?php

namespace Tests\Feature\Notify;

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Oauth\OAuthTestCase;

/** Accounts created by third-party login auto-registration also fire ext.user.registered. */
class OAuthRegisterEventTest extends OAuthTestCase
{
    public function testAutoRegisterFiresUserRegistered()
    {
        Event::fake(['ext.user.registered']);
        config(['v2board.oauth_auto_register' => 1]);
        $this->fakeGithub();
        [$state, $nonce] = $this->startFlow('github', []);
        $this->oauthCallback('github', $state, $nonce);
        $user = User::where('email', 'octo@example.com')->first();
        $this->assertNotNull($user);
        Event::assertDispatched('ext.user.registered', function ($name, $args) use ($user) {
            return $args[0]['user_id'] === $user->id && $args[0]['email'] === 'octo@example.com' && $args[0]['via'] === 'oauth:github';
        });
    }
}
