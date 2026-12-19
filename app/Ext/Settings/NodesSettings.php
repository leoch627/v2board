<?php

namespace App\Ext\Settings;

/**
 * Settings of the node monitoring features (area: nodes):
 * offline/recovery alerts, load alerts and samples, per-user per-node traffic.
 */
class NodesSettings
{
    const DEFAULTS = [
        'node_alert_enable' => 0,
        'node_alert_offline_seconds' => 600,
        'node_alert_basis' => 'any',
        'node_alert_quiet_minutes' => 30,
        'node_alert_notify_recovery' => 1,
        'node_alert_notify_admins' => 1,
        'node_alert_telegram_chat_id' => null,
        'node_load_alert_enable' => 0,
        'node_load_cpu_threshold' => 90,
        'node_load_mem_threshold' => 90,
        'node_load_disk_threshold' => 0,
        'node_load_alert_minutes' => 5,
        'node_load_sample_seconds' => 60,
        'node_load_retention_days' => 7,
        'node_user_stat_enable' => 1,
        'node_user_stat_user_visible' => 1,
        'node_user_stat_retention_days' => 180,
    ];

    public static function definitions(): array
    {
        $d = self::DEFAULTS;
        return [
            'group' => 'nodes',
            'title' => '节点监控与告警',
            'order' => 70,
            'fields' => [
                'node_alert_enable' => [
                    'label' => '启用节点掉线/恢复告警',
                    'type' => 'switch',
                    'default' => $d['node_alert_enable'],
                    'help' => '由计划任务每分钟检查一次。开启后取代原有的「节点掉线通知」（30 分钟、仅通知管理员、不通知恢复）。',
                ],
                'node_alert_offline_seconds' => [
                    'label' => '掉线判定阈值（秒）',
                    'type' => 'number',
                    'default' => $d['node_alert_offline_seconds'],
                    'rules' => 'integer|min:60|max:604800',
                    'help' => '节点超过该时间没有与面板通讯即视为掉线。',
                ],
                'node_alert_basis' => [
                    'label' => '掉线判定依据',
                    'type' => 'select',
                    'options' => ['any' => '最后通讯（拉取用户 / 推送流量 / 上报负载，任一即可）', 'push' => '最后推送流量'],
                    'default' => $d['node_alert_basis'],
                    'rules' => 'in:any,push',
                    'help' => '没有用户在线的节点可能不推送流量，按「最后推送」判断时可能误报。',
                ],
                'node_alert_quiet_minutes' => [
                    'label' => '告警静默期（分钟）',
                    'type' => 'number',
                    'default' => $d['node_alert_quiet_minutes'],
                    'rules' => 'integer|min:0|max:10080',
                    'help' => '同一节点在该时间内不重复发送告警（掉线与负载告警分别计算），静默期内的掉线不会通知，对应的恢复也不通知。0 表示不静默。',
                ],
                'node_alert_notify_recovery' => [
                    'label' => '发送恢复通知',
                    'type' => 'switch',
                    'default' => $d['node_alert_notify_recovery'],
                ],
                'node_alert_notify_admins' => [
                    'label' => '通知管理员（Telegram 私聊）',
                    'type' => 'switch',
                    'default' => $d['node_alert_notify_admins'],
                    'help' => '发送给已绑定 Telegram 的管理员，需在系统配置中启用 Telegram 机器人。',
                ],
                'node_alert_telegram_chat_id' => [
                    'label' => '额外通知的 Telegram 群组/频道',
                    'type' => 'text',
                    'rules' => ['regex:/^(-?\d{1,20}|@[A-Za-z0-9_]{5,64})$/'],
                    'placeholder' => '-1001234567890 或 @channel',
                    'help' => '可留空。填写群组 ID（通常以 -100 开头）或频道用户名，机器人需已加入并有发言权限。使用系统配置中的 Telegram Bot Token。',
                ],
                'node_load_alert_enable' => [
                    'label' => '启用节点负载告警',
                    'type' => 'switch',
                    'default' => $d['node_load_alert_enable'],
                    'help' => '需要节点后端上报负载（UniProxy status 接口，如 Xboard 兼容后端）。可在「节点监控」中为单个节点设置阈值或静音。',
                ],
                'node_load_cpu_threshold' => [
                    'label' => 'CPU 告警阈值（%）',
                    'type' => 'number',
                    'default' => $d['node_load_cpu_threshold'],
                    'rules' => 'integer|min:0|max:100',
                    'help' => '0 表示不检查。',
                ],
                'node_load_mem_threshold' => [
                    'label' => '内存告警阈值（%）',
                    'type' => 'number',
                    'default' => $d['node_load_mem_threshold'],
                    'rules' => 'integer|min:0|max:100',
                    'help' => '0 表示不检查。',
                ],
                'node_load_disk_threshold' => [
                    'label' => '磁盘告警阈值（%）',
                    'type' => 'number',
                    'default' => $d['node_load_disk_threshold'],
                    'rules' => 'integer|min:0|max:100',
                    'help' => '0 表示不检查。',
                ],
                'node_load_alert_minutes' => [
                    'label' => '持续时间（分钟）',
                    'type' => 'number',
                    'default' => $d['node_load_alert_minutes'],
                    'rules' => 'integer|min:0|max:1440',
                    'help' => '负载在该时间内持续超过阈值才告警；0 表示最近一次上报超过阈值即告警。',
                ],
                'node_load_sample_seconds' => [
                    'label' => '负载采样间隔（秒）',
                    'type' => 'number',
                    'default' => $d['node_load_sample_seconds'],
                    'rules' => 'integer|min:10|max:3600',
                    'help' => '每个节点在该间隔内最多保存一条负载记录，用于趋势图。',
                ],
                'node_load_retention_days' => [
                    'label' => '负载记录保留天数',
                    'type' => 'number',
                    'default' => $d['node_load_retention_days'],
                    'rules' => 'integer|min:1|max:365',
                ],
                'node_user_stat_enable' => [
                    'label' => '记录用户分节点流量',
                    'type' => 'switch',
                    'default' => $d['node_user_stat_enable'],
                    'help' => '按天记录每个用户在每个节点上的流量（stat 队列）。',
                ],
                'node_user_stat_user_visible' => [
                    'label' => '用户可查看分节点流量',
                    'type' => 'switch',
                    'default' => $d['node_user_stat_user_visible'],
                    'help' => '在用户中心扩展面板中显示「分节点流量」。',
                ],
                'node_user_stat_retention_days' => [
                    'label' => '分节点流量保留天数',
                    'type' => 'number',
                    'default' => $d['node_user_stat_retention_days'],
                    'rules' => 'integer|min:0|max:3650',
                    'help' => '每日清理，0 表示永久保留。',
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

    public static function int(string $key): int
    {
        return (int)self::value($key);
    }

    public static function on(string $key): bool
    {
        return (bool)(int)self::value($key);
    }
}
