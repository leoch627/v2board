<?php

namespace App\Ext\Settings;

/** Two-factor authentication (TOTP). See app/Ext/TwoFactor. */
class TwoFactorSettings
{
    public static function definitions(): array
    {
        return [
            'group' => 'two_factor',
            'title' => '两步验证',
            'order' => 40,
            'fields' => [
                'two_factor_enable' => [
                    'label' => '允许用户开启两步验证',
                    'type' => 'switch',
                    'default' => 1,
                    'help' => '用户可在「更多功能 → 两步验证」中绑定验证器（Google Authenticator、1Password 等）。关闭后不能新绑定，已开启的用户仍需验证',
                ],
                'two_factor_admin_force' => [
                    'label' => '强制管理员开启两步验证',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '开启后，未绑定两步验证的管理员只能访问绑定接口，其余后台操作会提示先完成绑定。请先确认自己已绑定',
                ],
                'two_factor_issuer' => [
                    'label' => '验证器中显示的名称',
                    'type' => 'text',
                    'rules' => 'string|max:64',
                    'placeholder' => 'V2Board',
                    'help' => '可留空，默认使用站点名称',
                ],
            ],
        ];
    }
}
