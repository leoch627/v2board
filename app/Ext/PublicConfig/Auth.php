<?php

namespace App\Ext\PublicConfig;

use App\Ext\Captcha\CaptchaService;
use App\Ext\TwoFactor\TwoFactorService;

/** Public captcha site key / scenes and 2FA availability for the ext modules. No secrets here. */
class Auth
{
    public static function get(string $mode): array
    {
        $siteKey = CaptchaService::siteKey();
        $scenes = [];
        foreach (CaptchaService::SCENES as $scene) {
            $scenes[$scene] = $siteKey !== null && CaptchaService::sceneEnabled($scene);
        }
        return [
            'captcha' => [
                'provider' => CaptchaService::provider(),
                'site_key' => $siteKey,
                'scenes' => $scenes,
                // the core bundle draws reCAPTCHA itself on register / send email code
                'bundle' => CaptchaService::bundleRecaptcha(),
            ],
            'two_factor' => [
                'enrolment' => TwoFactorService::enrolmentAllowed(),
                'admin_force' => $mode === 'admin' && TwoFactorService::adminForced(),
            ],
        ];
    }
}
