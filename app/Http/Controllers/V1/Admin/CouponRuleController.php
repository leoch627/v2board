<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\CouponRule;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Extra coupon rules + usage statistics (area: finance). */
class CouponRuleController extends Controller
{
    const USED_STATUSES = [1, 3, 4];

    /** Rules and usage summary of every coupon (or of ids[]). */
    public function summary(Request $request)
    {
        $request->validate(['ids' => 'nullable|array', 'ids.*' => 'integer']);
        $ids = $request->input('ids');
        $rules = CouponRule::query()->when($ids, function ($q) use ($ids) { $q->whereIn('coupon_id', $ids); })->get()->keyBy('coupon_id');
        $stats = $this->statsQuery()
            ->when($ids, function ($q) use ($ids) { $q->whereIn('o.coupon_id', $ids); })
            ->groupBy('o.coupon_id')
            ->get(['o.coupon_id', DB::raw('COUNT(*) AS used_count'), DB::raw('COUNT(DISTINCT o.user_id) AS user_count'),
                DB::raw(self::DISCOUNT_SQL . ' AS total_discount'), DB::raw('SUM(o.total_amount + IFNULL(o.balance_amount, 0)) AS total_paid')])
            ->keyBy('coupon_id');
        $couponIds = $ids ?: Coupon::pluck('id')->all();
        $data = [];
        foreach ($couponIds as $id) {
            $s = $stats[$id] ?? null;
            $data[] = [
                'coupon_id' => (int)$id,
                'rule' => isset($rules[$id]) ? $this->ruleArray($rules[$id]) : null,
                'used_count' => $s ? (int)$s->used_count : 0,
                'user_count' => $s ? (int)$s->user_count : 0,
                'total_discount' => $s ? (int)$s->total_discount : 0,
                'total_paid' => $s ? (int)$s->total_paid : 0,
            ];
        }
        return response(['data' => $data]);
    }

    public function save(Request $request)
    {
        $request->validate([
            'coupon_id' => 'required|integer|min:1',
            'new_user_only' => 'nullable|in:0,1',
            'first_order_only' => 'nullable|in:0,1',
            'allow_vip_stack' => 'nullable|in:0,1',
            'payment_ids' => 'nullable|array|max:50',
            'payment_ids.*' => 'integer|min:1',
        ]);
        $couponId = (int)$request->input('coupon_id');
        if (!Coupon::find($couponId)) {
            abort(500, '优惠券不存在');
        }
        $paymentIds = array_values(array_unique(array_map('intval', (array)$request->input('payment_ids', []))));
        if ($paymentIds && Payment::whereIn('id', $paymentIds)->count() !== count($paymentIds)) {
            abort(500, '支付方式不存在');
        }
        sort($paymentIds);
        $values = [
            'new_user_only' => (int)$request->input('new_user_only', 0),
            'first_order_only' => (int)$request->input('first_order_only', 0),
            'allow_vip_stack' => (int)$request->input('allow_vip_stack', 1),
            'payment_ids' => $paymentIds ?: null,
        ];
        if (!$values['new_user_only'] && !$values['first_order_only'] && $values['allow_vip_stack'] && !$paymentIds) {
            CouponRule::where('coupon_id', $couponId)->delete(); // no restriction left
            return response(['data' => null]);
        }
        $rule = CouponRule::updateOrCreate(['coupon_id' => $couponId], $values);
        return response(['data' => $this->ruleArray($rule->fresh())]);
    }

    /** Orders that used one coupon. */
    public function orders(Request $request)
    {
        $request->validate([
            'coupon_id' => 'required|integer|min:1',
            'all' => 'nullable|in:0,1',
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $builder = DB::table('v2_order AS o')
            ->leftJoin('v2_coupon_usage AS cu', 'cu.trade_no', '=', 'o.trade_no')
            ->where('o.coupon_id', (int)$request->input('coupon_id'));
        if (!$request->input('all')) $builder->whereIn('o.status', self::USED_STATUSES);
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('o.id', 'DESC')
            ->forPage((int)($request->input('current') ?: 1), (int)($request->input('page_size') ?: 20))
            ->get(['o.trade_no', 'o.user_id', 'o.plan_id', 'o.period', 'o.status', 'o.total_amount', 'o.balance_amount',
                'o.discount_amount', 'cu.discount_amount AS coupon_discount', 'o.paid_at', 'o.created_at']);
        $emails = User::whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('email', 'id');
        $data = $rows->map(function ($r) use ($emails) {
            $r = (array)$r;
            $r['email'] = $emails[$r['user_id']] ?? null;
            // orders from before the usage table: the whole discount (may include a VIP discount)
            $r['coupon_discount'] = $r['coupon_discount'] !== null ? (int)$r['coupon_discount'] : (int)$r['discount_amount'];
            return $r;
        });
        return response(['data' => $data, 'total' => $total]);
    }

    const DISCOUNT_SQL = 'SUM(COALESCE(cu.discount_amount, o.discount_amount, 0))';

    private function statsQuery()
    {
        return DB::table('v2_order AS o')
            ->leftJoin('v2_coupon_usage AS cu', 'cu.trade_no', '=', 'o.trade_no')
            ->whereNotNull('o.coupon_id')
            ->whereIn('o.status', self::USED_STATUSES);
    }

    private function ruleArray(CouponRule $rule): array
    {
        return [
            'new_user_only' => (int)$rule->new_user_only,
            'first_order_only' => (int)$rule->first_order_only,
            'allow_vip_stack' => (int)$rule->allow_vip_stack,
            'payment_ids' => array_values(array_map('intval', (array)$rule->payment_ids)),
        ];
    }
}
