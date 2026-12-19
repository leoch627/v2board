<?php

namespace App\Ext\Notify;

use App\Jobs\SendTelegramJob;
use App\Models\NotifyPref;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

/**
 * Telegram channel of the expiry / traffic reminders (same conditions as MailService):
 *  - expire: service expires within the next 24 hours
 *  - traffic: usage is between 95% and 100% of transfer_enable (at most once per 24 hours)
 * Only users with a telegram_id who opted in (v2_notify_pref) get a message.
 */
class TelegramReminder
{
    const CACHE_EXPIRE = 'EXT_NOTIFY_TG_REMIND_EXPIRE_';
    const CACHE_TRAFFIC = 'EXT_NOTIFY_TG_REMIND_TRAFFIC_';

    /** @return array{expire: int, traffic: int} number of messages queued */
    public function run(): array
    {
        $sent = ['expire' => 0, 'traffic' => 0];
        if (!NotifyPrefService::telegramAvailable()) return $sent;
        NotifyPref::where(function ($q) {
            $q->where('remind_expire_telegram', 1)->orWhere('remind_traffic_telegram', 1);
        })->chunkById(500, function ($prefs) use (&$sent) {
            $users = User::whereIn('id', $prefs->pluck('user_id'))
                ->whereNotNull('telegram_id')
                ->where('banned', 0)
                ->get()
                ->keyBy('id');
            foreach ($prefs as $pref) {
                $user = $users->get($pref->user_id);
                if (!$user) continue;
                if ($pref->remind_expire_telegram && $this->remindExpire($user)) $sent['expire']++;
                $expired = $user->expired_at !== null && $user->expired_at < time();
                if (!$expired && $pref->remind_traffic_telegram && $this->remindTraffic($user)) $sent['traffic']++;
            }
        }, 'user_id');
        return $sent;
    }

    public function remindExpire(User $user): bool
    {
        if (!($user->expired_at !== null && ($user->expired_at - 86400) < time() && $user->expired_at > time())) return false;
        $flag = self::CACHE_EXPIRE . $user->id . '_' . $user->expired_at;
        if (Cache::get($flag)) return false;
        Cache::put($flag, 1, 86400);
        $hours = max(1, (int)ceil(($user->expired_at - time()) / 3600));
        $text = sprintf(
            "⏰ 到期提醒\n您在 %s 的服务将于 %s 到期（约 %d 小时后），请及时续费以免影响使用。\n%s",
            config('v2board.app_name', 'V2Board'),
            date('Y-m-d H:i', (int)$user->expired_at),
            $hours,
            config('v2board.app_url')
        );
        SendTelegramJob::dispatch((int)$user->telegram_id, $text);
        return true;
    }

    public function remindTraffic(User $user): bool
    {
        $used = (int)$user->u + (int)$user->d;
        $total = (int)$user->transfer_enable;
        if (!$used || !$total) return false;
        $percentage = $used / $total * 100;
        if ($percentage < 95 || $percentage >= 100) return false;
        $flag = self::CACHE_TRAFFIC . $user->id;
        if (Cache::get($flag)) return false;
        Cache::put($flag, 1, 86400);
        $text = sprintf(
            "🚥 流量提醒\n您在 %s 的流量已使用 %d%%，剩余 %s。\n%s",
            config('v2board.app_name', 'V2Board'),
            (int)floor($percentage),
            Helper::trafficConvert($total - $used),
            config('v2board.app_url')
        );
        SendTelegramJob::dispatch((int)$user->telegram_id, $text);
        return true;
    }
}
