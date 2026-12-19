<?php

namespace App\Ext\Finance;

use App\Models\BalanceLog;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Admin refunds / partial refunds of a completed order (area: finance).
 *
 * - destination 'balance': credits the user's balance (ledger reason 'refund');
 *   'original': only records a refund that was paid back off-platform (no gateway call).
 * - the order row is locked and v2_order.refunded_total is raised with a
 *   conditional UPDATE, so concurrent requests can never refund more than was paid.
 * - commission is rolled back proportionally (cumulative over all refunds of the order):
 *   not yet paid (commission_status 0/1) -> v2_order.commission_balance is reduced;
 *   already paid (2) -> clawed back from every inviter in v2_commission_log for the order,
 *   from commission_balance (or balance when withdraw_close_enable, where payouts go to
 *   balance), never below 0; the shortfall is recorded and not retried.
 * - deposit (top-up) orders can only be refunded 'original'; the refunded amount plus the
 *   proportional deposit bonus (from the ledger) is deducted from the user's balance.
 * - optional plan revoke: a renewal is rolled back by its period, anything else expires now,
 *   only when the user still has the order's plan.
 */
class RefundService
{
    const METHODS = ['balance', 'original'];

    public static function paidAmount(Order $order): int
    {
        return (int)$order->total_amount + (int)$order->handling_amount + (int)$order->balance_amount;
    }

    public static function isDeposit(Order $order): bool
    {
        return (int)$order->type === 9 || $order->period === 'deposit';
    }

    public static function refundable(Order $order): int
    {
        return max(0, self::paidAmount($order) - (int)$order->refunded_total);
    }

    /** Why the order cannot be refunded at all, or null. */
    public static function blockReason(Order $order): ?string
    {
        if ((int)$order->status !== 3) {
            return '只能对已完成的订单退款';
        }
        if (self::paidAmount($order) <= 0) {
            return '该订单没有实际支付金额';
        }
        if (self::refundable($order) <= 0) {
            return '该订单已全额退款';
        }
        return null;
    }

    /**
     * @throws RefundException
     */
    public function refund(string $tradeNo, int $amount, string $method, bool $revokePlan = false, ?int $operatorId = null, ?string $remark = null): OrderRefund
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new RefundException('退款方式无效');
        }
        if ($amount <= 0) {
            throw new RefundException('退款金额必须大于 0');
        }
        $refund = DB::transaction(function () use ($tradeNo, $amount, $method, $revokePlan, $operatorId, $remark) {
            $order = Order::where('trade_no', $tradeNo)->lockForUpdate()->first();
            if (!$order) {
                throw new RefundException('订单不存在');
            }
            if ($reason = self::blockReason($order)) {
                throw new RefundException($reason);
            }
            $paid = self::paidAmount($order);
            $refundable = self::refundable($order);
            if ($amount > $refundable) {
                throw new RefundException('退款金额超过可退金额（最多可退 ' . number_format($refundable / 100, 2, '.', '') . '）');
            }
            $deposit = self::isDeposit($order);
            if ($deposit && $method === 'balance') {
                throw new RefundException('充值订单不能退回到余额，请选择原路退回');
            }
            // conditional update: the guard against refunding more than was paid
            $affected = Order::where('id', $order->id)
                ->whereRaw('`refunded_total` + ? <= ?', [$amount, $paid])
                ->update(['refunded_total' => DB::raw('`refunded_total` + ' . (int)$amount)]);
            if ($affected !== 1) {
                throw new RefundException('退款金额超过可退金额');
            }
            $refundedAfter = (int)$order->refunded_total + $amount;
            $previous = OrderRefund::where('order_id', $order->id)->get();

            $refund = new OrderRefund();
            $refund->order_id = $order->id;
            $refund->trade_no = $order->trade_no;
            $refund->user_id = $order->user_id;
            $refund->amount = $amount;
            $refund->method = $method;
            $refund->operator_id = $operatorId;
            $refund->remark = $remark === null ? null : mb_substr($remark, 0, 255);
            $refund->created_at = time();

            if ($deposit) {
                $refund->balance_deducted = $this->deductDeposit($order, $amount, $paid, $refundedAfter, $previous, $operatorId);
            }
            $this->rollbackCommission($order, $refund, $paid, $refundedAfter, $previous);

            if ($revokePlan && !$deposit) {
                $refund->plan_revoked = $this->revokePlan($order) ? 1 : 0;
            }

            if ($method === 'balance') {
                $user = User::lockForUpdate()->find($order->user_id);
                if (!$user) {
                    throw new RefundException('用户不存在');
                }
                $user->balance = (int)$user->balance + $amount;
                $user->save();
                $refund->save();
                BalanceLedger::changed($user->id, $amount, 'refund', 'order', $order->id, $operatorId, $user->balance);
            } else {
                $refund->save();
            }
            return $refund;
        });

        Event::dispatch('ext.order.refunded', [[
            'order_id' => $refund->order_id,
            'user_id' => $refund->user_id,
            'amount' => $refund->amount,
            'method' => $refund->method,
        ]]);
        return $refund->fresh();
    }

    /** Takes the refunded top-up (plus its share of the bonus) back out of the balance. */
    private function deductDeposit(Order $order, int $amount, int $paid, int $refundedAfter, $previous, ?int $operatorId): int
    {
        $bonus = (int)BalanceLog::where('ref_type', 'order')->where('ref_id', (string)$order->id)
            ->where('reason', 'deposit_bonus')->sum('delta');
        $bonusDeductedBefore = (int)$previous->sum('balance_deducted') - (int)$previous->sum('amount');
        $bonusShare = max(0, (int)round($bonus * $refundedAfter / $paid) - max(0, $bonusDeductedBefore));
        $deduct = $amount + $bonusShare;
        $user = User::lockForUpdate()->find($order->user_id);
        if (!$user) {
            throw new RefundException('用户不存在');
        }
        if ((int)$user->balance < $deduct) {
            throw new RefundException('用户余额不足，无法扣回充值金额（需扣回 ' . number_format($deduct / 100, 2, '.', '') . '）');
        }
        $user->balance = (int)$user->balance - $deduct;
        $user->save();
        BalanceLedger::changed($user->id, -$deduct, 'refund_deduct', 'order', $order->id, $operatorId, $user->balance);
        return $deduct;
    }

    private function rollbackCommission(Order $order, OrderRefund $refund, int $paid, int $refundedAfter, $previous): void
    {
        if (!$order->invite_user_id) {
            return;
        }
        $status = (int)$order->commission_status;
        if ($status === 0 || $status === 1) {
            $reducedBefore = (int)$previous->sum('commission_reduced');
            $original = (int)$order->commission_balance + $reducedBefore;
            if ($original <= 0) return;
            $target = (int)round($original * $refundedAfter / $paid);
            $delta = min(max(0, $target - $reducedBefore), (int)$order->commission_balance);
            if ($delta <= 0) return;
            Order::where('id', $order->id)->update(['commission_balance' => DB::raw('GREATEST(`commission_balance` - ' . (int)$delta . ', 0)')]);
            $refund->commission_reduced = $delta;
            return;
        }
        if ($status !== 2) {
            return; // 3 = invalid, nothing was or will be paid
        }
        $logs = CommissionLog::where('trade_no', $order->trade_no)->orderBy('id')->get();
        if ($logs->isEmpty()) return;
        $targetBefore = [];
        foreach ($previous as $prev) {
            foreach ((array)$prev->clawback_detail as $item) {
                $key = (string)($item['log_id'] ?? '');
                $targetBefore[$key] = ($targetBefore[$key] ?? 0) + (int)($item['target'] ?? 0);
            }
        }
        $toBalance = (bool)(int)config('v2board.withdraw_close_enable', 0);
        $detail = [];
        $targetSum = 0;
        $clawedSum = 0;
        foreach ($logs as $log) {
            $want = (int)round((int)$log->get_amount * $refundedAfter / $paid) - ($targetBefore[(string)$log->id] ?? 0);
            if ($want <= 0) continue;
            $inviter = User::lockForUpdate()->find($log->invite_user_id);
            $field = $toBalance ? 'balance' : 'commission_balance';
            $available = $inviter ? max(0, (int)$inviter->{$field}) : 0;
            $clawed = min($want, $available);
            if ($clawed > 0) {
                $inviter->{$field} = (int)$inviter->{$field} - $clawed;
                $inviter->save();
                if ($toBalance) {
                    BalanceLedger::changed($inviter->id, -$clawed, 'commission_clawback', 'order', $order->id, $refund->operator_id, $inviter->balance);
                }
            }
            $detail[] = [
                'log_id' => $log->id,
                'invite_user_id' => (int)$log->invite_user_id,
                'from' => $field,
                'target' => $want,
                'clawed' => $clawed,
                'shortfall' => $want - $clawed,
            ];
            $targetSum += $want;
            $clawedSum += $clawed;
        }
        $refund->commission_target = $targetSum;
        $refund->commission_clawback = $clawedSum;
        $refund->clawback_detail = $detail ?: null;
    }

    /** @return bool whether the plan was changed */
    private function revokePlan(Order $order): bool
    {
        if (!$order->plan_id || in_array($order->period, ['deposit', 'reset_price'], true)) {
            return false;
        }
        $user = User::lockForUpdate()->find($order->user_id);
        if (!$user || (int)$user->plan_id !== (int)$order->plan_id) {
            return false;
        }
        $now = time();
        if ($user->expired_at !== null && (int)$user->expired_at <= $now) {
            return false; // already expired
        }
        $months = OrderService::STR_TO_TIME[$order->period] ?? null;
        if ((int)$order->type === 2 && $months && $user->expired_at !== null) {
            $rolledBack = strtotime("-{$months} month", (int)$user->expired_at);
            $user->expired_at = max($now, $rolledBack);
        } else {
            $user->expired_at = $now;
        }
        return $user->save();
    }
}
