<?php

namespace App\Ext\Notify;

use App\Ext\Settings\NotifySettings;
use App\Models\CheckinLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Daily check-in reward (Telegram /checkin). Once per user per calendar day (app timezone),
 * enforced by a unique key. Reward is either traffic (MB added to transfer_enable) or balance (cents).
 */
class CheckinService
{
    public static function enabled(): bool
    {
        return (bool)NotifySettings::value('notify_checkin_enable');
    }

    public static function today(): int
    {
        return (int)date('Ymd');
    }

    public static function checkedInToday(User $user): ?CheckinLog
    {
        return CheckinLog::where('user_id', $user->id)->where('day', self::today())->first();
    }

    /**
     * @return array{reward_type: string, amount: int, log_id: int, balance_after: ?int, transfer_enable: int}
     * @throws CheckinException
     */
    public function checkin(User $user): array
    {
        if (!self::enabled()) {
            throw new CheckinException('签到功能未开启');
        }
        if ($user->banned) {
            throw new CheckinException('账户已被封禁');
        }
        $type = (string)NotifySettings::value('notify_checkin_reward_type');
        if (!in_array($type, ['traffic', 'balance'], true)) {
            $type = 'traffic';
        }
        $min = max(0, (int)NotifySettings::value('notify_checkin_min'));
        $max = max(0, (int)NotifySettings::value('notify_checkin_max'));
        if ($max < $min) {
            [$min, $max] = [$max, $min];
        }
        if (self::checkedInToday($user)) {
            throw new CheckinException('今天已经签到过了，明天再来吧');
        }
        $amount = random_int($min, $max);
        $day = self::today();

        DB::beginTransaction();
        try {
            $log = CheckinLog::create([
                'user_id' => $user->id,
                'day' => $day,
                'reward_type' => $type,
                'amount' => $amount,
                'created_at' => time(),
            ]);
            $locked = User::lockForUpdate()->find($user->id);
            if ($type === 'traffic') {
                $locked->transfer_enable = (int)$locked->transfer_enable + $amount * 1024 * 1024;
            } else {
                $locked->balance = (int)$locked->balance + $amount;
            }
            if (!$locked->save()) {
                throw new CheckinException('签到失败，请稍后再试');
            }
            DB::commit();
        } catch (QueryException $e) {
            DB::rollBack();
            // unique (user_id, day): a concurrent check-in won the race
            if (($e->errorInfo[1] ?? null) == 1062) {
                throw new CheckinException('今天已经签到过了，明天再来吧');
            }
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($type === 'balance' && $amount > 0) {
            Event::dispatch('ext.balance.changed', [[
                'user_id' => (int)$locked->id,
                'delta' => $amount,
                'balance_after' => (int)$locked->balance,
                'reason' => 'checkin',
                'ref_type' => 'checkin',
                'ref_id' => (int)$log->id,
                'operator_id' => null,
            ]]);
        }

        return [
            'reward_type' => $type,
            'amount' => $amount,
            'log_id' => (int)$log->id,
            'balance_after' => $type === 'balance' ? (int)$locked->balance : null,
            'transfer_enable' => (int)$locked->transfer_enable,
        ];
    }
}
