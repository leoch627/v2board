<?php

namespace App\Services\Audit;

use App\Ext\Settings\SubscribeLogSettings;
use App\Jobs\SendEmailJob;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\TelegramService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Subscription access log + leak detection.
 *
 * record() is called once per successful subscription pull (ClientController@subscribe).
 * Cost per pull: one INSERT plus, when leak detection is on, one cache GET/PUT
 * (a small ip => last_seen map per user, kept for the detection window).
 * Notifications are queued (SendTelegramJob / SendEmailJob).
 */
class SubscribeLogService
{
    const IPS_KEY = 'ext_sub_leak_ips_';
    const ALERTED_KEY = 'ext_sub_leak_alerted_';

    /** Never throws: a logging problem must not break the subscription. */
    public static function record(Request $request, $user, ?string $protocol = null): void
    {
        try {
            if (!$user || !isset($user->id)) {
                return;
            }
            $ip = (string)$request->ip();
            if ((int)SubscribeLogSettings::value('sub_log_enable')) {
                $userAgent = (string)$request->header('User-Agent', '');
                SubscribeLog::insert([
                    'user_id' => (int)$user->id,
                    'ip' => mb_substr($ip, 0, 64),
                    'user_agent' => $userAgent === '' ? null : mb_substr(mb_convert_encoding($userAgent, 'UTF-8', 'UTF-8'), 0, 255),
                    'client' => $protocol ? mb_substr(strtolower(class_basename($protocol)), 0, 32) : null,
                    'created_at' => time(),
                ]);
            }
            if ((int)SubscribeLogSettings::value('sub_leak_detect_enable') && $ip !== '') {
                self::detectLeak($user, $ip);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** IPv6 addresses are grouped by /64 (privacy extensions rotate the host part). */
    public static function ipGroup(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin !== false) {
                return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
            }
        }
        return $ip;
    }

    public static function detectLeak($user, string $ip): void
    {
        $window = max(1, (int)SubscribeLogSettings::value('sub_leak_window_minutes')) * 60;
        $threshold = max(1, (int)SubscribeLogSettings::value('sub_leak_ip_threshold'));
        $now = time();
        $key = self::IPS_KEY . $user->id;

        $map = Cache::get($key);
        if (!is_array($map)) {
            $map = [];
        }
        $map = array_filter($map, function ($seen) use ($now, $window) {
            return is_int($seen) && $seen > $now - $window;
        });
        $map['ip:' . self::ipGroup($ip)] = $now;
        $cap = $threshold * 2 + 10;
        if (count($map) > $cap) {
            arsort($map);
            $map = array_slice($map, 0, $cap, true);
        }
        Cache::put($key, $map, $window);

        $distinct = count($map);
        if ($distinct <= $threshold) {
            return;
        }
        // debounce: at most one alert per user per window
        if (!Cache::add(self::ALERTED_KEY . $user->id, $now, $window)) {
            return;
        }
        $ips = array_map(function ($k) {
            return substr($k, 3);
        }, array_keys($map));
        self::onLeak((int)$user->id, $distinct, (int)($window / 60), $ips);
    }

    private static function onLeak(int $userId, int $distinct, int $windowMinutes, array $ips): void
    {
        $user = User::find($userId);
        if (!$user) {
            return;
        }
        $action = SubscribeLogSettings::value('sub_leak_action') === 'reset' ? 'reset' : 'notify';
        if ($action === 'reset') {
            self::resetSubscription($user);
            Cache::forget(self::IPS_KEY . $userId);
        }
        $actionText = $action === 'reset' ? '已自动重置订阅链接' : '仅通知';

        try {
            $message = sprintf(
                "订阅泄露告警\n———————————————\n用户ID：%d\n邮箱：%s\n%d 分钟内不同 IP 数：%d\n处理：%s",
                $user->id,
                $user->email,
                $windowMinutes,
                $distinct,
                $actionText
            );
            (new TelegramService())->sendMessageWithAdmin($message);
        } catch (\Throwable $e) {
            // ignore
        }

        try {
            $content = "检测到您的订阅链接在 {$windowMinutes} 分钟内被 {$distinct} 个不同的 IP 地址拉取，订阅链接可能已经泄露。\n";
            $content .= $action === 'reset'
                ? "为保护您的账户，系统已自动重置您的订阅链接，请登录后在客户端中重新导入新的订阅链接。"
                : "如非本人操作，请尽快登录并在「订阅访问记录」中点击「重置订阅链接」，然后在客户端中重新导入。";
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => config('v2board.app_name', 'V2Board') . ' 订阅链接异常访问提醒',
                'template_name' => 'notify',
                'template_value' => [
                    'name' => config('v2board.app_name', 'V2Board'),
                    'content' => e($content),
                    'url' => config('v2board.app_url'),
                ],
            ]);
        } catch (\Throwable $e) {
            // ignore
        }

        try {
            if (class_exists('App\\Services\\WebhookService') && method_exists('App\\Services\\WebhookService', 'dispatch')) {
                \App\Services\WebhookService::dispatch('subscribe.leak_detected', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'distinct_ips' => $distinct,
                    'window_minutes' => $windowMinutes,
                    'ips' => array_slice($ips, 0, 50),
                    'action' => $action,
                    'detected_at' => time(),
                ]);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /** Same as UserController@resetSecurity, plus the one-time-link caches of the old token. */
    public static function resetSubscription(User $user): void
    {
        $oldToken = $user->token;
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $user->save();
        if ($oldToken) {
            $otp = Cache::get("otp_{$oldToken}");
            if (is_string($otp) && $otp !== '') {
                Cache::forget("otpn_{$otp}");
            }
            Cache::forget("otp_{$oldToken}");
        }
    }
}
