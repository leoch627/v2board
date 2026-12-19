<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Finance\RefundException;
use App\Ext\Finance\RefundService;
use App\Http\Controllers\Controller;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\Request;

/** Order refunds / partial refunds (area: finance). */
class OrderRefundController extends Controller
{
    const ORDER_STATUS = [0 => '待支付', 1 => '开通中', 2 => '已取消', 3 => '已完成', 4 => '已折抵'];
    const COMMISSION_STATUS = [0 => '待确认', 1 => '发放中', 2 => '有效(已发放)', 3 => '无效'];

    /** Order summary + refund history for the refund dialog. */
    public function order(Request $request)
    {
        $request->validate(['trade_no' => 'required|string|max:36']);
        $order = Order::where('trade_no', trim($request->input('trade_no')))->first();
        if (!$order) {
            abort(500, '订单不存在');
        }
        $user = User::find($order->user_id);
        $inviter = $order->invite_user_id ? User::find($order->invite_user_id) : null;
        $plan = $order->plan_id ? Plan::find($order->plan_id) : null;
        $deposit = RefundService::isDeposit($order);
        return response(['data' => [
            'trade_no' => $order->trade_no,
            'user_id' => $order->user_id,
            'email' => $user->email ?? null,
            'user_balance' => (int)($user->balance ?? 0),
            'plan_name' => $deposit ? '充值' : ($plan->name ?? null),
            'period' => $order->period,
            'type' => (int)$order->type,
            'status' => (int)$order->status,
            'status_label' => self::ORDER_STATUS[(int)$order->status] ?? (string)$order->status,
            'total_amount' => (int)$order->total_amount,
            'handling_amount' => (int)$order->handling_amount,
            'balance_amount' => (int)$order->balance_amount,
            'paid_amount' => RefundService::paidAmount($order),
            'refunded_total' => (int)$order->refunded_total,
            'refundable' => RefundService::refundable($order),
            'block_reason' => RefundService::blockReason($order),
            'methods' => $deposit ? ['original'] : RefundService::METHODS,
            'is_deposit' => $deposit,
            'invite_user_email' => $inviter->email ?? null,
            'commission_status' => (int)$order->commission_status,
            'commission_status_label' => self::COMMISSION_STATUS[(int)$order->commission_status] ?? '',
            'commission_balance' => (int)$order->commission_balance,
            'commission_paid' => (int)CommissionLog::where('trade_no', $order->trade_no)->sum('get_amount'),
            'paid_at' => $order->paid_at,
            'created_at' => $order->created_at,
            'refunds' => $this->decorate(OrderRefund::where('order_id', $order->id)->orderBy('id', 'DESC')->get()),
        ]]);
    }

    public function create(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string|max:36',
            'amount' => 'required|integer|min:1',
            'method' => 'required|in:balance,original',
            'revoke_plan' => 'nullable|in:0,1,true,false',
            'remark' => 'nullable|string|max:255',
        ]);
        $revoke = in_array((string)$request->input('revoke_plan'), ['1', 'true'], true);
        try {
            $refund = (new RefundService())->refund(
                trim($request->input('trade_no')),
                (int)$request->input('amount'),
                $request->input('method'),
                $revoke,
                (int)$request->user['id'],
                $request->input('remark')
            );
        } catch (RefundException $e) {
            abort(500, $e->getMessage());
        }
        return response(['data' => $this->decorate(collect([$refund]))[0]]);
    }

    public function fetch(Request $request)
    {
        $request->validate([
            'trade_no' => 'nullable|string|max:36',
            'user_id' => 'nullable|integer|min:1',
            'method' => 'nullable|in:balance,original',
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $builder = OrderRefund::query();
        if ($request->input('trade_no')) $builder->where('trade_no', trim($request->input('trade_no')));
        if ($request->input('user_id')) $builder->where('user_id', (int)$request->input('user_id'));
        if ($request->input('method')) $builder->where('method', $request->input('method'));
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('id', 'DESC')
            ->forPage((int)($request->input('current') ?: 1), (int)($request->input('page_size') ?: 20))
            ->get();
        return response(['data' => $this->decorate($rows), 'total' => $total]);
    }

    private function decorate($rows): array
    {
        $ids = $rows->pluck('user_id')->merge($rows->pluck('operator_id'))->filter()->unique()->values();
        $emails = $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->pluck('email', 'id');
        return $rows->map(function (OrderRefund $row) use ($emails) {
            $item = $row->toArray();
            $item['email'] = $emails[$row->user_id] ?? null;
            $item['operator_email'] = $row->operator_id ? ($emails[$row->operator_id] ?? null) : null;
            return $item;
        })->values()->all();
    }
}
