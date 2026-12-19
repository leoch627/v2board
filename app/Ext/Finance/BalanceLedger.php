<?php

namespace App\Ext\Finance;

use App\Models\BalanceLog;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Balance ledger (area: finance).
 *
 * Every change of v2_user.balance should be announced with the string event
 * 'ext.balance.changed' (see docs/ext events). The core places that change
 * the balance call BalanceLedger::changed(), which fires that event; other
 * features may fire it themselves:
 *
 *   Event::dispatch('ext.balance.changed', [[
 *       'user_id' => 1, 'delta' => -500, 'balance_after' => 1200,
 *       'reason' => 'bulk_adjust', 'ref_type' => 'order', 'ref_id' => 42, 'operator_id' => 7,
 *   ]]);
 *
 * FinanceListeners records each event in v2_balance_log. Fire the event inside
 * the same DB transaction as the balance change so both roll back together.
 */
class BalanceLedger
{
    const EVENT = 'ext.balance.changed';

    /** Known reasons and their labels. Other [a-z0-9_] reasons are stored as given. */
    const REASONS = [
        'deposit' => '充值',
        'deposit_bonus' => '充值赠送',
        'order_pay' => '余额支付订单',
        'order_cancel_refund' => '取消订单退回',
        'surplus_refund' => '变更订阅折抵退回',
        'refund' => '订单退款',
        'refund_deduct' => '充值退款扣回',
        'commission_transfer' => '佣金划转',
        'commission_income' => '推广佣金入账',
        'commission_clawback' => '佣金追回',
        'giftcard' => '礼品卡',
        'auto_renew' => '自动续费',
        'admin_adjust' => '管理员调整',
        'bulk_adjust' => '批量调整',
        'other' => '其他',
    ];

    /**
     * Announce a balance change that has already been applied to the user row.
     * $balanceAfter defaults to the user's current balance (read inside the caller's transaction).
     */
    public static function changed(int $userId, $delta, string $reason, ?string $refType = null, $refId = null, ?int $operatorId = null, $balanceAfter = null, ?string $remark = null): void
    {
        $delta = (int)round((float)$delta);
        if ($delta === 0 || $userId <= 0) {
            return;
        }
        if ($balanceAfter === null) {
            $balanceAfter = User::where('id', $userId)->value('balance');
        }
        Event::dispatch(self::EVENT, [[
            'user_id' => $userId,
            'delta' => $delta,
            'balance_after' => $balanceAfter === null ? null : (int)round((float)$balanceAfter),
            'reason' => $reason,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'operator_id' => $operatorId,
            'remark' => $remark,
        ]]);
    }

    /** Listener of 'ext.balance.changed'. Never throws: a ledger failure must not break a payment flow. */
    public static function record($payload): ?BalanceLog
    {
        try {
            $row = self::normalize(is_array($payload) ? $payload : []);
            if ($row === null) {
                return null;
            }
            return BalanceLog::create($row);
        } catch (\Throwable $e) {
            Log::warning('balance ledger: failed to record change: ' . $e->getMessage());
            return null;
        }
    }

    public static function normalize(array $p): ?array
    {
        $userId = isset($p['user_id']) && is_numeric($p['user_id']) ? (int)$p['user_id'] : 0;
        $delta = isset($p['delta']) && is_numeric($p['delta']) ? (int)round((float)$p['delta']) : 0;
        if ($userId <= 0 || $delta === 0) {
            return null;
        }
        $reason = isset($p['reason']) && is_string($p['reason']) ? strtolower(trim($p['reason'])) : '';
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason)) {
            $reason = 'other';
        }
        $balanceAfter = $p['balance_after'] ?? null;
        if ($balanceAfter === null || !is_numeric($balanceAfter)) {
            $balanceAfter = User::where('id', $userId)->value('balance');
        }
        $str = function ($v, int $max) {
            if ($v === null || $v === '' || !is_scalar($v)) return null;
            return mb_substr((string)$v, 0, $max);
        };
        $operator = $p['operator_id'] ?? null;
        return [
            'user_id' => $userId,
            'delta' => $delta,
            'balance_after' => $balanceAfter === null ? null : (int)round((float)$balanceAfter),
            'reason' => $reason,
            'ref_type' => $str($p['ref_type'] ?? null, 32),
            'ref_id' => $str($p['ref_id'] ?? null, 64),
            'operator_id' => is_numeric($operator) && (int)$operator > 0 ? (int)$operator : null,
            'remark' => $str($p['remark'] ?? null, 255),
            'created_at' => time(),
        ];
    }

    public static function label(string $reason): string
    {
        return self::REASONS[$reason] ?? $reason;
    }
}
