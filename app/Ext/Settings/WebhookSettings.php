<?php

namespace App\Ext\Settings;

/** Settings of outgoing webhooks (area: notify). Endpoints themselves are managed in the 「Webhook」 module. */
class WebhookSettings
{
    const DEFAULTS = [
        'webhook_allow_private_ip' => 0,
        'webhook_max_attempts' => 5,
        'webhook_timeout' => 10,
        'webhook_log_retention_days' => 30,
    ];

    public static function definitions(): array
    {
        return [
            'group' => 'webhook',
            'title' => 'Webhook 推送',
            'order' => 91,
            'fields' => [
                'webhook_allow_private_ip' => [
                    'label' => '允许推送到内网地址',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['webhook_allow_private_ip'],
                    'help' => '默认关闭：拒绝指向内网、回环、链路本地等地址的 Webhook（防止 SSRF）。仅在推送目标确实位于内网时开启。',
                ],
                'webhook_max_attempts' => [
                    'label' => '最大投递次数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['webhook_max_attempts'],
                    'rules' => 'integer|min:1|max:10',
                    'help' => '失败后按 10 秒、1 分钟、5 分钟、30 分钟、2 小时……的间隔重试，包含首次投递',
                ],
                'webhook_timeout' => [
                    'label' => '请求超时（秒）',
                    'type' => 'number',
                    'default' => self::DEFAULTS['webhook_timeout'],
                    'rules' => 'integer|min:1|max:30',
                ],
                'webhook_log_retention_days' => [
                    'label' => '投递日志保留天数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['webhook_log_retention_days'],
                    'rules' => 'integer|min:0|max:3650',
                    'help' => '每日清理，0 表示永久保留',
                ],
            ],
        ];
    }

    public static function value(string $key)
    {
        $value = config('v2board.' . $key);
        if ($value === null || $value === '') {
            return self::DEFAULTS[$key] ?? null;
        }
        return $value;
    }
}
