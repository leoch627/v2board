<?php

namespace App\Ext\Settings;

use App\Ext\OAuth\OAuthManager;

/** Settings for third-party login (GitHub / Google / Telegram). */
class OauthSettings
{
    public static function definitions(): array
    {
        $callback = function ($provider) {
            try {
                return OAuthManager::callbackUrl($provider);
            } catch (\Throwable $e) {
                return '/api/v1/passport/oauth/' . $provider . '/callback';
            }
        };
        return [
            'group' => 'oauth',
            'title' => '第三方登录',
            'order' => 20,
            'fields' => [
                'oauth_github_enable' => [
                    'label' => '启用 GitHub 登录',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '在 GitHub Settings → Developer settings → OAuth Apps 创建应用，回调地址填写 ' . $callback('github'),
                ],
                'oauth_github_client_id' => [
                    'label' => 'GitHub Client ID',
                    'type' => 'text',
                    'rules' => 'string|max:255',
                ],
                'oauth_github_client_secret' => [
                    'label' => 'GitHub Client Secret',
                    'type' => 'password',
                    'rules' => 'string|max:255',
                ],
                'oauth_google_enable' => [
                    'label' => '启用 Google 登录',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '在 Google Cloud Console 创建 OAuth 客户端（Web 应用），已获授权的重定向 URI 填写 ' . $callback('google'),
                ],
                'oauth_google_client_id' => [
                    'label' => 'Google Client ID',
                    'type' => 'text',
                    'rules' => 'string|max:255',
                ],
                'oauth_google_client_secret' => [
                    'label' => 'Google Client Secret',
                    'type' => 'password',
                    'rules' => 'string|max:255',
                ],
                'oauth_telegram_enable' => [
                    'label' => '启用 Telegram 登录',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '使用系统配置中的 Telegram Bot Token；需在 @BotFather 中通过 /setdomain 将本站域名设置为机器人的登录域名',
                ],
                'oauth_telegram_bot_username' => [
                    'label' => 'Telegram 机器人用户名',
                    'type' => 'text',
                    'rules' => ['regex:/^@?[A-Za-z0-9_]{3,64}$/'],
                    'help' => '可留空，留空时通过 getMe 自动获取（缓存一天）',
                ],
                'oauth_telegram_legacy_login' => [
                    'label' => '允许机器人绑定的 Telegram 登录',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '默认关闭。开启后，已通过机器人 /bind 绑定 Telegram 的用户可直接使用 Telegram 登录。风险：机器人绑定只需订阅地址，订阅地址泄露的账户可能被他人绑定后直接登录。建议保持关闭，让用户在用户中心重新绑定 Telegram',
                ],
                'oauth_link_by_email' => [
                    'label' => '按已验证邮箱关联账户',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '开启后，第三方平台已验证的邮箱与已有账户邮箱相同时，直接登录该账户并自动绑定（Telegram 不提供邮箱）',
                ],
                'oauth_auto_register' => [
                    'label' => '第三方登录自动注册',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '开启后，使用已验证邮箱首次登录且无对应账户时自动注册（遵循停止注册、强制邀请、邮箱白名单、IP 注册限制与试用计划等规则）',
                ],
                'oauth_callback_base' => [
                    'label' => '回调地址前缀',
                    'type' => 'text',
                    'rules' => 'url|max:255',
                    'placeholder' => 'https://example.com',
                    'help' => '可留空，默认使用站点网址（app_url）。用于生成第三方平台的回调地址',
                ],
            ],
        ];
    }
}
