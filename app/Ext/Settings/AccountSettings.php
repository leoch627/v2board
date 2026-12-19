<?php

namespace App\Ext\Settings;

/**
 * Settings of the account area: self-service data export / deletion (#17)
 * and the online-devices panel (#18). See app/Ext/Account.
 */
class AccountSettings
{
    const DEFAULTS = [
        'account_export_enable' => 1,
        'account_self_delete_enable' => 0,
        'account_delete_grace_days' => 7,
        'account_devices_enable' => 1,
        'account_devices_logout_enable' => 1,
    ];

    public static function get(string $key)
    {
        return config('v2board.' . $key, self::DEFAULTS[$key] ?? null);
    }

    public static function definitions(): array
    {
        return [
            'group' => 'account',
            'title' => '账户自助（导出 / 注销 / 在线设备）',
            'order' => 80,
            'fields' => [
                'account_export_enable' => [
                    'label' => '允许用户导出个人数据',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['account_export_enable'],
                    'help' => '用户可下载一份 JSON，包含资料（不含密码、令牌、UUID）、订单、工单及消息、邀请码、佣金记录和流量统计汇总。',
                ],
                'account_self_delete_enable' => [
                    'label' => '允许用户自助注销账户',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['account_self_delete_enable'],
                    'help' => '默认关闭。注销需要重新输入密码（已开启两步验证的用户还需验证码）。注销为匿名化处理：邮箱改为 deleted-<id>@deleted.invalid，密码随机，UUID / 订阅令牌重置，解绑 Telegram 与第三方登录，清空套餐并封禁；订单与佣金记录保留用于对账；该用户工单的标题与全部消息内容被清除，附件删除。管理员与员工账户不能自助注销。',
                ],
                'account_delete_grace_days' => [
                    'label' => '注销冷静期（天）',
                    'type' => 'number',
                    'default' => self::DEFAULTS['account_delete_grace_days'],
                    'rules' => 'integer|min:0|max:365',
                    'help' => '0 表示立即注销。大于 0 时，申请后用户会被登出，冷静期内重新登录即自动撤销；到期后由定时任务 account:process-deletions 执行。',
                ],
                'account_devices_enable' => [
                    'label' => '用户可查看在线设备',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['account_devices_enable'],
                    'help' => '显示节点上报的当前在线 IP（节点名称、最后上报时间）。',
                ],
                'account_devices_logout_enable' => [
                    'label' => '允许「下线所有设备」',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['account_devices_logout_enable'],
                    'help' => '节点协议不支持按 IP 踢下线，因此该操作会重置用户 UUID（订阅链接不变）：节点下次同步用户列表时旧 UUID 失效、连接断开，用户需在客户端更新订阅后才能重新连接。',
                ],
            ],
        ];
    }
}
