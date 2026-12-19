<?php

namespace App\Ext\Account;

use App\Ext\Settings\AccountSettings;
use App\Ext\TicketAttachment\TicketAttachmentService;
use App\Models\AccountDeletion;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\AuthService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service account deletion (#17).
 *
 * Deletion = anonymisation, the user row stays so orders / commission logs
 * keep pointing at a valid id for accounting:
 *  - email -> deleted-<id>@deleted.invalid, random password, new uuid + token,
 *    telegram unbound, third-party login bindings removed, remarks / last login ip cleared,
 *    plan, group, traffic quota, expiry, device & speed limit cleared, banned = 1
 *  - kept: orders, commission logs, balance fields, invite relations, traffic stats (numbers only)
 *  - tickets: subject replaced, the content of every message (user's and staff replies,
 *    which often quote personal data) replaced, tickets closed, attachments deleted
 *  - invite codes are disabled (status 1), subscription access log rows deleted (if that table exists)
 *  - all login sessions removed
 * Then 'ext.account.deleted' {user_id} is fired so other features can drop their data.
 *
 * With a grace period the request only logs the user out; logging in again before
 * execute_at cancels it (AuthService fires ext.user.login, see CancelDeletionOnLogin).
 * `php artisan account:process-deletions` (scheduled) executes due requests.
 */
class AccountDeletionService
{
    const DELETED_DOMAIN = 'deleted.invalid';
    const REMOVED_TEXT = '[用户已注销，内容已删除]';

    public static function enabled(): bool
    {
        return (bool)(int)AccountSettings::get('account_self_delete_enable');
    }

    public static function graceDays(): int
    {
        return max(0, (int)AccountSettings::get('account_delete_grace_days'));
    }

    public static function pending(int $userId): ?AccountDeletion
    {
        return AccountDeletion::where('user_id', $userId)
            ->where('status', AccountDeletion::STATUS_PENDING)
            ->orderBy('id', 'DESC')
            ->first();
    }

    public static function isAnonymised(User $user): bool
    {
        return (bool)preg_match('/^deleted-\d+@' . preg_quote(self::DELETED_DOMAIN, '/') . '$/', (string)$user->email);
    }

    /** Admin and staff accounts must not delete themselves (it could lock everyone out). */
    public static function canSelfDelete(User $user): bool
    {
        return !$user->is_admin && !$user->is_staff && !self::isAnonymised($user);
    }

    /**
     * Records the request (credentials are checked by the caller).
     * Returns the request row; with a grace period of 0 the account is anonymised at once.
     */
    public function request(User $user, ?string $ip = null): AccountDeletion
    {
        $now = time();
        $grace = self::graceDays();
        $row = DB::transaction(function () use ($user, $ip, $now, $grace) {
            $existing = AccountDeletion::where('user_id', $user->id)
                ->where('status', AccountDeletion::STATUS_PENDING)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }
            return AccountDeletion::create([
                'user_id' => $user->id,
                'status' => AccountDeletion::STATUS_PENDING,
                'request_ip' => $ip ? mb_substr($ip, 0, 64) : null,
                'requested_at' => $now,
                'execute_at' => $now + $grace * 86400,
            ]);
        });

        if ($row->execute_at <= $now) {
            $this->execute($row);
        } else {
            // logged out everywhere: logging in again is how the user cancels
            (new AuthService($user))->removeAllSession();
        }
        return $row->fresh();
    }

    public function cancel(int $userId, string $reason): bool
    {
        return AccountDeletion::where('user_id', $userId)
            ->where('status', AccountDeletion::STATUS_PENDING)
            ->update([
                'status' => AccountDeletion::STATUS_CANCELLED,
                'cancelled_at' => time(),
                'cancel_reason' => mb_substr($reason, 0, 32),
                'updated_at' => time(),
            ]) > 0;
    }

    /** Executes all due requests. Returns ['done' => n, 'cancelled' => n]. */
    public function processDue(int $limit = 200): array
    {
        $result = ['done' => 0, 'cancelled' => 0];
        $rows = AccountDeletion::where('status', AccountDeletion::STATUS_PENDING)
            ->where('execute_at', '<=', time())
            ->orderBy('id')
            ->limit($limit)
            ->get();
        foreach ($rows as $row) {
            // fallback for a missed ext.user.login: a session opened after the request means the user came back
            if ($this->loggedInSince((int)$row->user_id, (int)$row->requested_at)) {
                if ($this->cancel((int)$row->user_id, 'login')) {
                    $result['cancelled']++;
                }
                continue;
            }
            if ($this->execute($row)) {
                $result['done']++;
            }
        }
        return $result;
    }

    private function loggedInSince(int $userId, int $since): bool
    {
        $sessions = (array)Cache::get(CacheKey::get('USER_SESSIONS', $userId), []);
        foreach ($sessions as $meta) {
            if (is_array($meta) && (int)($meta['login_at'] ?? 0) > $since) {
                return true;
            }
        }
        return false;
    }

    /** Anonymises the account of a pending request. */
    public function execute(AccountDeletion $row): bool
    {
        $userId = (int)$row->user_id;
        $done = DB::transaction(function () use ($row, $userId) {
            $locked = AccountDeletion::where('id', $row->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== AccountDeletion::STATUS_PENDING) {
                return false;
            }
            $user = User::where('id', $userId)->lockForUpdate()->first();
            if ($user) {
                $this->anonymise($user);
            }
            $locked->status = AccountDeletion::STATUS_DONE;
            $locked->done_at = time();
            $locked->request_ip = null;
            $locked->save();
            return true;
        });
        if (!$done) {
            return false;
        }

        $this->afterCommit($userId);
        Event::dispatch('ext.account.deleted', [['user_id' => $userId]]);
        return true;
    }

    private function anonymise(User $user): void
    {
        $id = (int)$user->id;
        $user->email = 'deleted-' . $id . '@' . self::DELETED_DOMAIN;
        $user->password = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $user->password_algo = null;
        $user->password_salt = null;
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $user->telegram_id = null;
        $user->remarks = null;
        $user->last_login_ip = null;
        $user->plan_id = null;
        $user->group_id = null;
        $user->transfer_enable = 0;
        $user->expired_at = 0;
        $user->device_limit = null;
        $user->speed_limit = null;
        $user->auto_renewal = 0;
        $user->remind_expire = 0;
        $user->remind_traffic = 0;
        $user->banned = 1;
        $user->save();

        $ticketIds = Ticket::where('user_id', $id)->pluck('id')->all();
        if ($ticketIds) {
            Ticket::whereIn('id', $ticketIds)->update([
                'subject' => self::REMOVED_TEXT,
                'status' => 1,
                'updated_at' => time(),
            ]);
            TicketMessage::whereIn('ticket_id', $ticketIds)->update([
                'message' => self::REMOVED_TEXT,
                'updated_at' => time(),
            ]);
            TicketAttachmentService::deleteForTickets($ticketIds);
        }
        // the user's own uploads on tickets of others (should not exist, but be thorough)
        TicketAttachmentService::deleteByUploader($id);

        DB::table('v2_invite_code')->where('user_id', $id)->update(['status' => 1, 'updated_at' => time()]);

        if (Schema::hasTable('v2_user_oauth')) {
            DB::table('v2_user_oauth')->where('user_id', $id)->delete();
        }
        if (Schema::hasTable('v2_subscribe_log')) {
            DB::table('v2_subscribe_log')->where('user_id', $id)->delete();
        }
    }

    /** Cache cleanup that must not be rolled back with the transaction. */
    private function afterCommit(int $userId): void
    {
        $user = User::find($userId);
        if ($user) {
            (new AuthService($user))->removeAllSession();
        }
        Cache::forget('ALIVE_IP_USER_' . $userId);
    }
}
