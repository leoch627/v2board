<?php

namespace App\Ext\Settings;

/**
 * Settings of the admin operation audit log (area: audit).
 */
class AuditSettings
{
    const DEFAULTS = [
        'audit_log_retention_days' => 180,
    ];

    public static function definitions(): array
    {
        return [
            'group' => 'audit',
            'title' => '操作审计日志',
            'order' => 30,
            'fields' => [
                'audit_log_retention_days' => [
                    'label' => '审计日志保留天数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['audit_log_retention_days'],
                    'rules' => 'integer|min:0|max:3650',
                    'help' => '所有后台非 GET 操作都会被记录（敏感参数已脱敏）。每日清理超过该天数的记录，0 表示永久保留。',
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
