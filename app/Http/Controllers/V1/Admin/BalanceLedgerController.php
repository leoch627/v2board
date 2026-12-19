<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Finance\BalanceLedger;
use App\Http\Controllers\Controller;
use App\Http\Controllers\V1\User\BalanceController;
use App\Models\BalanceLog;
use App\Models\User;
use Illuminate\Http\Request;

/** Per-user balance ledger (area: finance). */
class BalanceLedgerController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|integer|min:1',
            'email' => 'nullable|string|max:128',
            'reason' => 'nullable|string|max:32',
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);
        $user = null;
        if ($request->input('user_id')) {
            $user = User::find((int)$request->input('user_id'));
        } elseif ($request->input('email')) {
            $user = User::where('email', trim($request->input('email')))->first();
        }
        if (($request->input('user_id') || $request->input('email')) && !$user) {
            abort(500, '用户不存在');
        }
        $builder = BalanceLog::query();
        if ($user) $builder->where('user_id', $user->id);
        if ($request->input('reason')) $builder->where('reason', $request->input('reason'));
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('id', 'DESC')->forPage($current, $pageSize)->get();
        $tradeNos = BalanceController::tradeNos($rows);
        $emails = User::whereIn('id', $rows->pluck('user_id')->merge($rows->pluck('operator_id'))->filter()->unique()->values())
            ->pluck('email', 'id');
        $data = $rows->map(function ($row) use ($tradeNos, $emails) {
            $item = $row->toArray();
            $item['reason_label'] = BalanceLedger::label($row->reason);
            $item['email'] = $emails[$row->user_id] ?? null;
            $item['operator_email'] = $row->operator_id ? ($emails[$row->operator_id] ?? null) : null;
            $item['trade_no'] = $row->ref_type === 'order' ? ($tradeNos[$row->ref_id] ?? null) : null;
            return $item;
        });
        return response([
            'data' => $data,
            'total' => $total,
            'user' => $user ? ['id' => $user->id, 'email' => $user->email, 'balance' => (int)$user->balance] : null,
            'reasons' => BalanceLedger::REASONS,
        ]);
    }
}
