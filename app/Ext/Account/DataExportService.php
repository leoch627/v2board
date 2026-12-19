<?php

namespace App\Ext\Account;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the "download my data" JSON (#17). Only the user's own data, and never
 * secrets: no password hash / algo / salt, no subscription token, no uuid
 * (both are connection credentials), no admin remarks, no internal flags.
 * Money in cents, times as unix timestamps (like the API).
 */
class DataExportService
{
    const FORMAT_VERSION = 1;

    public function build(User $user): array
    {
        $id = (int)$user->id;
        return [
            'format_version' => self::FORMAT_VERSION,
            'generated_at' => time(),
            'site' => (string)config('v2board.app_name', 'V2Board'),
            'profile' => $this->profile($user),
            'orders' => $this->orders($id),
            'tickets' => $this->tickets($id),
            'invite_codes' => DB::table('v2_invite_code')->where('user_id', $id)->orderBy('id')
                ->get(['code', 'status', 'pv', 'created_at'])->all(),
            'invited_users_count' => DB::table('v2_user')->where('invite_user_id', $id)->count(),
            'commission_logs' => DB::table('v2_commission_log')->where('invite_user_id', $id)->orderBy('id')
                ->get(['trade_no', 'order_amount', 'get_amount', 'created_at'])->all(),
            'traffic' => $this->traffic($id),
            'third_party_logins' => $this->oauth($id),
            'subscription_access_log' => $this->subscribeLog($id),
            'online_devices' => (new OnlineDeviceService())->list($id)['devices'],
        ];
    }

    private function profile(User $user): array
    {
        $plan = $user->plan_id ? DB::table('v2_plan')->where('id', $user->plan_id)->value('name') : null;
        $sessions = (array)Cache::get(\App\Utils\CacheKey::get('USER_SESSIONS', $user->id), []);
        return [
            'id' => (int)$user->id,
            'email' => $user->email,
            'created_at' => (int)$user->created_at,
            'last_login_at' => $user->last_login_at ? (int)$user->last_login_at : null,
            'last_login_ip' => $user->last_login_ip ? long2ip((int)$user->last_login_ip) : null,
            'invited_by_user' => $user->invite_user_id ? true : false,
            'telegram_bound' => !empty($user->telegram_id),
            'balance' => (int)$user->balance,
            'commission_balance' => (int)$user->commission_balance,
            'discount' => $user->discount,
            'commission_rate' => $user->commission_rate,
            'plan_id' => $user->plan_id,
            'plan_name' => $plan,
            'expired_at' => $user->expired_at === null ? null : (int)$user->expired_at,
            'transfer_enable' => (int)$user->transfer_enable,
            'upload' => (int)$user->u,
            'download' => (int)$user->d,
            'device_limit' => $user->device_limit,
            'speed_limit' => $user->speed_limit,
            'auto_renewal' => (int)$user->auto_renewal,
            'remind_expire' => (int)$user->remind_expire,
            'remind_traffic' => (int)$user->remind_traffic,
            'banned' => (int)$user->banned,
            'login_sessions' => array_values(array_map(function ($meta) {
                return [
                    'ip' => $meta['ip'] ?? null,
                    'login_at' => $meta['login_at'] ?? null,
                    'user_agent' => $meta['ua'] ?? null,
                ];
            }, array_filter($sessions, 'is_array'))),
        ];
    }

    private function orders(int $userId): array
    {
        $plans = DB::table('v2_plan')->pluck('name', 'id');
        return DB::table('v2_order')->where('user_id', $userId)->orderBy('id')->get([
            'trade_no', 'plan_id', 'type', 'period', 'total_amount', 'handling_amount', 'discount_amount',
            'surplus_amount', 'refund_amount', 'balance_amount', 'status', 'paid_at', 'created_at',
        ])->map(function ($o) use ($plans) {
            $o = (array)$o;
            $o['plan_name'] = $plans[$o['plan_id']] ?? null;
            return $o;
        })->all();
    }

    private function tickets(int $userId): array
    {
        $tickets = DB::table('v2_ticket')->where('user_id', $userId)->orderBy('id')
            ->get(['id', 'subject', 'level', 'status', 'reply_status', 'created_at', 'updated_at']);
        if ($tickets->isEmpty()) {
            return [];
        }
        $ids = $tickets->pluck('id')->all();
        $messages = DB::table('v2_ticket_message')->whereIn('ticket_id', $ids)->orderBy('id')
            ->get(['id', 'ticket_id', 'user_id', 'message', 'created_at'])->groupBy('ticket_id');
        $attachments = Schema::hasTable('v2_ticket_attachment')
            ? DB::table('v2_ticket_attachment')->whereIn('ticket_id', $ids)->whereNotNull('message_id')
                ->get(['id', 'message_id', 'mime', 'size', 'width', 'height', 'created_at'])->groupBy('message_id')
            : collect();
        return $tickets->map(function ($t) use ($messages, $attachments, $userId) {
            $t = (array)$t;
            $t['messages'] = collect($messages[$t['id']] ?? [])->map(function ($m) use ($attachments, $userId) {
                return [
                    'from' => (int)$m->user_id === $userId ? 'me' : 'support',
                    'message' => $m->message,
                    'created_at' => (int)$m->created_at,
                    'attachments' => collect($attachments[$m->id] ?? [])->map(function ($a) {
                        return (array)$a;
                    })->values()->all(),
                ];
            })->values()->all();
            return $t;
        })->all();
    }

    private function traffic(int $userId): array
    {
        // group by day in SQL, by month in PHP (the app time zone, not the DB session's)
        $days = DB::table('v2_stat_user')->where('user_id', $userId)
            ->selectRaw('record_at, SUM(u) AS u, SUM(d) AS d')
            ->groupBy('record_at')
            ->orderBy('record_at')
            ->get();
        $months = [];
        foreach ($days as $r) {
            $m = date('Y-m', (int)$r->record_at);
            $months[$m] = $months[$m] ?? ['month' => $m, 'upload' => 0, 'download' => 0];
            $months[$m]['upload'] += (int)$r->u;
            $months[$m]['download'] += (int)$r->d;
        }
        return [
            'total_upload' => (int)$days->sum('u'),
            'total_download' => (int)$days->sum('d'),
            'by_month' => array_values($months),
        ];
    }

    private function oauth(int $userId): array
    {
        if (!Schema::hasTable('v2_user_oauth')) {
            return [];
        }
        return DB::table('v2_user_oauth')->where('user_id', $userId)
            ->get(['provider', 'provider_username', 'provider_email', 'created_at'])->all();
    }

    private function subscribeLog(int $userId): array
    {
        if (!Schema::hasTable('v2_subscribe_log')) {
            return [];
        }
        return DB::table('v2_subscribe_log')->where('user_id', $userId)->orderBy('id', 'DESC')->limit(1000)
            ->get(['ip', 'user_agent', 'client', 'created_at'])->all();
    }
}
