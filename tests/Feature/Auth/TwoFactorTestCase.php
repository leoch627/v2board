<?php

namespace Tests\Feature\Auth;

use App\Ext\TwoFactor\Totp;
use App\Ext\TwoFactor\TwoFactorService;
use App\Models\User;
use App\Models\UserTwoFactor;
use Tests\DatabaseTestCase;

abstract class TwoFactorTestCase extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.two_factor_enable' => 1,
            'v2board.two_factor_admin_force' => 0,
            'v2board.password_limit_enable' => 0,
            'v2board.captcha_scene_login' => 0,
            'v2board.captcha_scene_register' => 0,
            'v2board.captcha_scene_email_verify' => 0,
            'v2board.captcha_scene_forget' => 0,
        ]);
    }

    protected function adminUrl(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }

    /** Enrols $user through the service; returns [secret, recovery codes]. */
    protected function enrol(User $user): array
    {
        $setup = TwoFactorService::beginSetup($user);
        $codes = TwoFactorService::confirmSetup($user, Totp::code($setup['secret'], Totp::step()));
        return [$setup['secret'], $codes];
    }

    /** A valid code that has not been used yet (the step after the last used one). */
    protected function nextCode(User $user, string $secret): string
    {
        $record = UserTwoFactor::where('user_id', $user->id)->first();
        $step = max(Totp::step(), (int)$record->last_used_step + 1);
        return Totp::code($secret, $step);
    }
}
