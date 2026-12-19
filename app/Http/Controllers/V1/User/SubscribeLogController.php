<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\SubscribeLog;
use Illuminate\Http\Request;

/**
 * "订阅访问记录": the logged-in user's own subscription pulls (area: audit).
 */
class SubscribeLogController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'limit' => 'nullable|integer|min:1|max:200',
        ]);
        $limit = (int)($request->input('limit') ?: 50);
        $userId = (int)$request->user['id'];

        $rows = SubscribeLog::where('user_id', $userId)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get(['ip', 'user_agent', 'client', 'created_at']);
        $distinct = SubscribeLog::where('user_id', $userId)
            ->where('created_at', '>=', time() - 86400)
            ->distinct()
            ->count('ip');
        return response([
            'data' => [
                'list' => $rows,
                'distinct_ip_24h' => $distinct,
            ],
        ]);
    }
}
