<?php

namespace App\Ext\PublicConfig;

use App\Ext\OAuth\OAuthManager;

/** Enabled third-party login providers for the user frontend. No secrets here. */
class Oauth
{
    public static function get(string $mode): array
    {
        if ($mode !== 'user') {
            return [];
        }
        $providers = OAuthManager::enabledProviders();
        $bot = null;
        if (in_array('telegram', $providers, true)) {
            $bot = OAuthManager::telegramBotUsername();
            if ($bot === null) {
                $providers = array_values(array_diff($providers, ['telegram']));
            }
        }
        return ['oauth' => [
            'providers' => $providers,
            'telegram_bot' => $bot,
            // only decides whether the buttons are also shown on the register page
            'auto_register' => (bool)(int)OAuthManager::setting('oauth_auto_register', 0),
        ]];
    }
}
