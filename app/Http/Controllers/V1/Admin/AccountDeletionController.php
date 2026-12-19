<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Account\AccountDeletionService;
use App\Http\Controllers\Controller;
use App\Models\AccountDeletion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Admin view of self-service account deletion requests (#17). Routes: AccountRoute.php. */
class AccountDeletionController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2',
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $pageSize = (int)($request->input('pageSize') ?: 20);
        $current = (int)($request->input('current') ?: 1);
        $query = AccountDeletion::query();
        if ($request->filled('status')) {
            $query->where('status', (int)$request->input('status'));
        }
        $total = (clone $query)->count();
        $rows = $query->orderBy('id', 'DESC')->forPage($current, $pageSize)->get();
        $emails = DB::table('v2_user')->whereIn('id', $rows->pluck('user_id')->all())->pluck('email', 'id');
        return response([
            'data' => $rows->map(function (AccountDeletion $r) use ($emails) {
                return [
                    'id' => $r->id,
                    'user_id' => $r->user_id,
                    'email' => $emails[$r->user_id] ?? null,
                    'status' => $r->status,
                    'requested_at' => $r->requested_at,
                    'execute_at' => $r->execute_at,
                    'cancelled_at' => $r->cancelled_at,
                    'cancel_reason' => $r->cancel_reason,
                    'done_at' => $r->done_at,
                ];
            })->all(),
            'total' => $total,
        ]);
    }

    public function cancel(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|min:1']);
        if (!(new AccountDeletionService())->cancel((int)$request->input('user_id'), 'admin')) {
            abort(404, '没有待执行的注销申请');
        }
        return response(['data' => true]);
    }

    public function execute(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|min:1']);
        $row = AccountDeletionService::pending((int)$request->input('user_id'));
        if (!$row) {
            abort(404, '没有待执行的注销申请');
        }
        (new AccountDeletionService())->execute($row);
        return response(['data' => true]);
    }
}
