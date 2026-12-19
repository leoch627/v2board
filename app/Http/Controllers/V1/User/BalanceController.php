<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\Finance\BalanceLedger;
use App\Ext\Finance\DepositTiers;
use App\Http\Controllers\Controller;
use App\Models\BalanceLog;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "余额充值 / 余额明细" (area: finance). Top-up orders themselves are created
 * through the existing POST /user/order/save (plan_id=0, period=deposit).
 */
class BalanceController extends Controller
{
    public function depositInfo(Request $request)
    {
        $user = User::find($request->user['id']);
        return response([
            'data' => [
                'balance' => (int)($user->balance ?? 0),
                'tiers' => DepositTiers::tiers(),
                'currency' => config('v2board.currency', 'CNY'),
                'currency_symbol' => config('v2board.currency_symbol', '¥'),
                // OrderController::save rejects amounts >= 9999999 cents
                'max_amount' => 9999998,
            ],
        ]);
    }

    public function bonusPreview(Request $request)
    {
        $request->validate(['amount' => 'required|integer|min:1|max:9999998']);
        $amount = (int)$request->input('amount');
        $bonus = DepositTiers::bonusFor($amount);
        return response(['data' => ['amount' => $amount, 'bonus' => $bonus, 'get_amount' => $amount + $bonus]]);
    }

    public function ledger(Request $request)
    {
        $request->validate([
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:100',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);
        $builder = BalanceLog::where('user_id', (int)$request->user['id']);
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('id', 'DESC')
            ->forPage($current, $pageSize)
            ->get(['id', 'delta', 'balance_after', 'reason', 'ref_type', 'ref_id', 'created_at']);
        $tradeNos = self::tradeNos($rows);
        $data = $rows->map(function ($row) use ($tradeNos) {
            return [
                'id' => $row->id,
                'delta' => $row->delta,
                'balance_after' => $row->balance_after,
                'reason' => $row->reason,
                'reason_label' => BalanceLedger::label($row->reason),
                'trade_no' => $row->ref_type === 'order' ? ($tradeNos[$row->ref_id] ?? null) : null,
                'created_at' => $row->created_at,
            ];
        });
        return response(['data' => $data, 'total' => $total]);
    }

    /** order id => trade_no for the rows that reference an order. */
    public static function tradeNos($rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->ref_type === 'order' && ctype_digit((string)$row->ref_id)) $ids[] = (int)$row->ref_id;
        }
        if (!$ids) return [];
        return \App\Models\Order::whereIn('id', array_unique($ids))->pluck('trade_no', 'id')
            ->mapWithKeys(function ($no, $id) { return [(string)$id => $no]; })->all();
    }
}
