<?php

namespace App\Ext\Settings;

/**
 * Settings of the subscription access log and leak detection (area: audit).
 */
class SubscribeLogSettings
{
    const DEFAULTS = [
        'sub_log_enable' => 1,
        'sub_log_retention_days' => 30,
        'sub_leak_detect_enable' => 0,
        'sub_leak_window_minutes' => 60,
        'sub_leak_ip_threshold' => 10,
        'sub_leak_action' => 'notify',
    ];

    public static function definitions(): array
    {
        return [
            'group' => 'sub_log',
            'title' => '订阅访问日志与泄露检测',
            'order' => 32,
            'fields' => [
                'sub_log_enable' => [
                    'label' => '记录订阅访问日志',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['sub_log_enable'],
                    'help' => '记录每次成功的订阅拉取（时间、IP、UA、客户端），用户可在「订阅访问记录」中查看自己的记录。',
                ],
                'sub_log_retention_days' => [
                    'label' => '订阅日志保留天数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['sub_log_retention_days'],
                    'rules' => 'integer|min:0|max:3650',
                    'help' => '每日清理超过该天数的订阅访问记录，0 表示永久保留。',
                ],
                'sub_leak_detect_enable' => [
                    'label' => '启用订阅泄露检测',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['sub_leak_detect_enable'],
                    'help' => '同一用户的订阅在时间窗口内被超过阈值个不同 IP 拉取时触发（IPv6 按 /64 网段计算）。每个用户每个窗口最多告警一次。',
                ],
                'sub_leak_window_minutes' => [
                    'label' => '检测时间窗口（分钟）',
                    'type' => 'number',
                    'default' => self::DEFAULTS['sub_leak_window_minutes'],
                    'rules' => 'integer|min:1|max:10080',
                ],
                'sub_leak_ip_threshold' => [
                    'label' => '不同 IP 数阈值',
                    'type' => 'number',
                    'default' => self::DEFAULTS['sub_leak_ip_threshold'],
                    'rules' => 'integer|min:1|max:1000',
                    'help' => '窗口内不同 IP 数超过该值即判定为疑似泄露。',
                ],
                'sub_leak_action' => [
                    'label' => '触发后的处理',
                    'type' => 'select',
                    'options' => [
                        'notify' => '仅通知（Telegram 通知管理员 + 邮件通知用户）',
                        'reset' => '通知并自动重置订阅链接（UUID 与 Token）',
                    ],
                    'default' => self::DEFAULTS['sub_leak_action'],
                    'rules' => 'in:notify,reset',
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
