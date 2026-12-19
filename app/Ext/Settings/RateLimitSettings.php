<?php

namespace App\Ext\Settings;

/**
 * Settings of the configurable API rate limiting (area: audit).
 *
 * Every scene has one "max requests" field per dimension
 * (rate_limit_<scene>_<dimension>, 0 = that dimension is not limited) and a
 * shared window (rate_limit_<scene>_window, minutes).
 */
class RateLimitSettings
{
    /**
     * scene => [label, default window (minutes), [dimension => default max]]
     * Dimensions: ip (client IP), email (request "email"), token (subscribe token), user (logged-in user id).
     */
    const SCENES = [
        'login' => ['登录', 10, ['ip' => 30, 'email' => 10]],
        'register' => ['注册', 60, ['ip' => 10]],
        'forget' => ['找回密码', 60, ['ip' => 10, 'email' => 5]],
        'email_verify' => ['发送邮箱验证码', 60, ['ip' => 20, 'email' => 6]],
        'subscribe' => ['订阅拉取', 60, ['token' => 120, 'ip' => 1000]],
        'public' => ['公共接口（邀请 PV / 站点配置）', 1, ['ip' => 120]],
        'order' => ['下单 / 结账', 10, ['user' => 30]],
        'ticket' => ['工单提交 / 回复', 10, ['user' => 20]],
        'redeem' => ['礼品卡兑换 / 优惠券校验', 10, ['user' => 10]],
        'quick_login' => ['快捷登录链接', 10, ['ip' => 20]],
    ];

    const DIMENSION_LABELS = [
        'ip' => '每 IP',
        'email' => '每邮箱',
        'token' => '每订阅 Token',
        'user' => '每用户',
    ];

    const GLOBAL_DEFAULTS = [
        'rate_limit_enable' => 1,
        'rate_limit_skip_private_ip' => 1,
        'rate_limit_whitelist' => '',
    ];

    private static $defaults = null;

    public static function defaults(): array
    {
        if (self::$defaults !== null) {
            return self::$defaults;
        }
        $defaults = self::GLOBAL_DEFAULTS;
        foreach (self::SCENES as $scene => [$label, $window, $dims]) {
            foreach ($dims as $dim => $max) {
                $defaults["rate_limit_{$scene}_{$dim}"] = $max;
            }
            $defaults["rate_limit_{$scene}_window"] = $window;
        }
        return self::$defaults = $defaults;
    }

    public static function definitions(): array
    {
        $fields = [
            'rate_limit_enable' => [
                'label' => '启用接口频率限制（总开关）',
                'type' => 'switch',
                'default' => 1,
                'help' => '关闭后所有场景均不限制。超限返回 HTTP 429 与 Retry-After。节点通讯接口 (/api/v1/server, /api/v2/server) 永不限制。',
            ],
            'rate_limit_skip_private_ip' => [
                'label' => '内网/回环 IP 不按 IP 限制',
                'type' => 'switch',
                'default' => 1,
                'help' => '客户端 IP 取自 $request->ip()（未配置可信代理时即 REMOTE_ADDR）。经反向代理 / webman 部署且未配置可信代理时，所有请求的 IP 都是 127.0.0.1 或内网地址，开启此项可避免所有用户共用一个 IP 计数。',
            ],
            'rate_limit_whitelist' => [
                'label' => 'IP 白名单',
                'type' => 'textarea',
                'default' => '',
                'rules' => 'string|max:5000',
                'help' => '每行或逗号分隔一个 IP 或 CIDR，命中的请求不受任何限制。',
            ],
        ];
        foreach (self::SCENES as $scene => [$label, $window, $dims]) {
            foreach ($dims as $dim => $max) {
                $fields["rate_limit_{$scene}_{$dim}"] = [
                    'label' => "{$label}：" . self::DIMENSION_LABELS[$dim] . '最多请求次数',
                    'type' => 'number',
                    'default' => $max,
                    'rules' => 'integer|min:0|max:1000000',
                    'help' => '0 表示不限制',
                ];
            }
            $fields["rate_limit_{$scene}_window"] = [
                'label' => "{$label}：时间窗口（分钟）",
                'type' => 'number',
                'default' => $window,
                'rules' => 'integer|min:1|max:10080',
            ];
        }
        return [
            'group' => 'rate_limit',
            'title' => '接口频率限制',
            'order' => 31,
            'fields' => $fields,
        ];
    }

    public static function value(string $key)
    {
        $value = config('v2board.' . $key);
        if ($value === null || $value === '') {
            return self::defaults()[$key] ?? null;
        }
        return $value;
    }
}
