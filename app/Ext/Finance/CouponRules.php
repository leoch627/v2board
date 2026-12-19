<?php

namespace App\Ext\Finance;

use App\Models\Coupon;
use App\Models\CouponRule;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;

/**
 * Extra coupon rules (area: finance), stored in v2_coupon_rule keyed by coupon_id.
 * A coupon without a row behaves exactly as before.
 *
 *  - new_user_only     the user has no earlier paid order (status 1/3/4 with a paid amount; top-ups excluded)
 *  - first_order_only  only for a new purchase (order type 新购): not a renewal, plan change or data reset
 *  - allow_vip_stack   0 = not usable by a user who has a VIP discount (v2_user.discount)
 *  - payment_ids       allowed payment methods, enforced at checkout (OrderController::checkout)
 *
 * CouponService::check() calls check(); CouponService::use() calls recordUsage(), which keeps the
 * coupon part of the discount (v2_order.discount_amount also holds the VIP discount) for statistics.
 */
class CouponRules
{
    const MESSAGES = [
        'new_user' => ['仅限新用户（无已支付订单）使用该优惠券', 'This coupon is only for new users without a paid order'],
        'first_order' => ['该优惠券仅限新购订阅使用，不能用于续费、变更或重置流量', 'This coupon is only valid for a new purchase'],
        'vip_stack' => ['该优惠券不能与您的会员折扣同时使用', 'This coupon cannot be combined with your member discount'],
        'payment' => ['该优惠券仅限以下支付方式：', 'This coupon can only be paid with: '],
    ];

    public static function rule(int $couponId): ?CouponRule
    {
        return CouponRule::find($couponId);
    }

    /** Throws (abort 500) when the coupon may not be used by this user / plan / period. */
    public static function check(?Coupon $coupon, $userId, $planId = null, $period = null): void
    {
        if (!$coupon) return;
        $rule = self::rule((int)$coupon->id);
        if (!$rule) return;
        $user = $userId ? User::find($userId) : null;
        if (!$user) return;
        if ($rule->new_user_only && self::hasPaidOrder($user)) {
            abort(500, self::message('new_user'));
        }
        if ($rule->first_order_only && !self::isNewPurchase($user, $planId, $period)) {
            abort(500, self::message('first_order'));
        }
        if (!$rule->allow_vip_stack && (int)$user->discount > 0) {
            abort(500, self::message('vip_stack'));
        }
    }

    /** Payment-method restriction, called at checkout once the method is known. */
    public static function checkPayment(Order $order, int $paymentId): void
    {
        if (!$order->coupon_id) return;
        $rule = self::rule((int)$order->coupon_id);
        $allowed = $rule ? array_values(array_filter(array_map('intval', (array)$rule->payment_ids))) : [];
        if (!$allowed || in_array($paymentId, $allowed, true)) return;
        $names = Payment::whereIn('id', $allowed)->where('enable', 1)->pluck('name')->all();
        abort(500, self::message('payment') . ($names ? implode(', ', $names) : '-'));
    }

    public static function recordUsage(Order $order, ?Coupon $coupon): void
    {
        if (!$coupon || !$order->trade_no) return;
        CouponUsage::updateOrCreate(['trade_no' => $order->trade_no], [
            'coupon_id' => (int)$coupon->id,
            'user_id' => (int)$order->user_id,
            'discount_amount' => (int)round((float)$order->discount_amount),
            'created_at' => time(),
        ]);
    }

    public static function hasPaidOrder(User $user): bool
    {
        return Order::where('user_id', $user->id)
            ->whereIn('status', [1, 3, 4])
            ->where('period', '!=', 'deposit')
            ->whereRaw('(`total_amount` + IFNULL(`balance_amount`, 0)) > 0')
            ->exists();
    }

    /** Same decision as OrderService::setOrderType: type 1 (新购). */
    public static function isNewPurchase(User $user, $planId, $period): bool
    {
        if ($period === 'deposit' || $period === 'reset_price') return false;
        if ($user->plan_id === null) return true;
        return !($user->expired_at === null || (int)$user->expired_at > time());
    }

    public static function message(string $key): string
    {
        $zh = strpos((string)app()->getLocale(), 'zh') === 0;
        return self::MESSAGES[$key][$zh ? 0 : 1];
    }
}
