<?php

namespace App\Ext\Settings;

/** Settings of the notify area: Telegram reminders and the Telegram /checkin reward. */
class NotifySettings
{
    const DEFAULTS = [
        'notify_telegram_remind_enable' => 0,
        'notify_checkin_enable' => 0,
        'notify_checkin_reward_type' => 'traffic',
        'notify_checkin_min' => 100,
        'notify_checkin_max' => 500,
    ];

    public static function definitions(): array
    {
        return [
            'group' => 'notify',
            'title' => '通知与 Telegram 机器人',
            'order' => 90,
            'fields' => [
                'notify_telegram_remind_enable' => [
                    'label' => '启用 Telegram 到期/流量提醒',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['notify_telegram_remind_enable'],
                    'help' => '默认关闭。开启后，已绑定 Telegram 且在「通知偏好」中选择了 Telegram 渠道的用户，会在服务到期前 24 小时内、流量使用达到 95% 时收到机器人消息（每日 11:30 检查，需要开启 Telegram 机器人）。邮件提醒不受影响。',
                ],
                'notify_checkin_enable' => [
                    'label' => '启用机器人每日签到 /checkin',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['notify_checkin_enable'],
                    'help' => '默认关闭。已绑定 Telegram 的用户每天可签到一次，获得随机奖励。',
                ],
                'notify_checkin_reward_type' => [
                    'label' => '签到奖励类型',
                    'type' => 'select',
                    'options' => ['traffic' => '流量（MB）', 'balance' => '余额（分）'],
                    'default' => self::DEFAULTS['notify_checkin_reward_type'],
                    'rules' => 'in:traffic,balance',
                ],
                'notify_checkin_min' => [
                    'label' => '签到奖励最小值',
                    'type' => 'number',
                    'default' => self::DEFAULTS['notify_checkin_min'],
                    'rules' => 'integer|min:0|max:10000000',
                    'help' => '流量单位为 MB，余额单位为分（100 = 1 元）',
                ],
                'notify_checkin_max' => [
                    'label' => '签到奖励最大值',
                    'type' => 'number',
                    'default' => self::DEFAULTS['notify_checkin_max'],
                    'rules' => 'integer|min:0|max:10000000',
                    'help' => '奖励在最小值与最大值之间随机（含两端）',
                ],
            ],
        ];
    }

    /** Current value; empty/null falls back to the default (ExtSettings stores '' as null). */
    public static function value(string $key)
    {
        $value = config('v2board.' . $key);
        if ($value === null || $value === '') {
            return self::DEFAULTS[$key] ?? null;
        }
        return $value;
    }
}
