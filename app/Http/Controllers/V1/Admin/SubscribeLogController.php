<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscribeLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin view of subscription pulls (area: audit).
 */
class SubscribeLogController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|integer|min:1',
            'email' => 'nullable|string|max:64',
            'ip' => 'nullable|string|max:64',
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);

        $builder = SubscribeLog::query();
        if ($request->input('user_id')) {
            $builder->where('user_id', (int)$request->input('user_id'));
        }
        $email = $request->input('email');
        if (is_string($email) && trim($email) !== '') {
            $ids = User::where('email', 'like', '%' . AuditLogController::escapeLike(trim($email)) . '%')
                ->limit(200)
                ->pluck('id');
            $builder->whereIn('user_id', $ids->all() ?: [0]);
        }
        $ip = $request->input('ip');
        if (is_string($ip) && trim($ip) !== '') {
            $builder->where('ip', 'like', AuditLogController::escapeLike(trim($ip)) . '%');
        }
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('id', 'DESC')->forPage($current, $pageSize)->get();
        $emails = User::whereIn('id', $rows->pluck('user_id')->unique()->all() ?: [0])->pluck('email', 'id');
        $rows->each(function ($row) use ($emails) {
            $row->email = $emails[$row->user_id] ?? null;
        });
        return response([
            'data' => $rows,
            'total' => $total,
        ]);
    }

    /** Users whose subscription was pulled from the most distinct IPs in the last N hours. */
    public function suspicious(Request $request)
    {
        $request->validate([
            'hours' => 'nullable|integer|min:1|max:720',
            'limit' => 'nullable|integer|min:1|max:200',
            'min_ips' => 'nullable|integer|min:1|max:100000',
        ]);
        $hours = (int)($request->input('hours') ?: 24);
        $limit = (int)($request->input('limit') ?: 50);
        $minIps = (int)($request->input('min_ips') ?: 2);
        $since = time() - $hours * 3600;

        $rows = SubscribeLog::where('created_at', '>=', $since)
            ->groupBy('user_id')
            ->select([
                'user_id',
                DB::raw('COUNT(DISTINCT ip) AS distinct_ips'),
                DB::raw('COUNT(*) AS pulls'),
                DB::raw('MAX(created_at) AS last_at'),
            ])
            ->havingRaw('COUNT(DISTINCT ip) >= ?', [$minIps])
            ->orderBy('distinct_ips', 'DESC')
            ->orderBy('pulls', 'DESC')
            ->limit($limit)
            ->get();
        $users = User::whereIn('id', $rows->pluck('user_id')->all() ?: [0])
            ->get(['id', 'email', 'banned'])
            ->keyBy('id');
        $data = $rows->map(function ($row) use ($users) {
            $user = $users[$row->user_id] ?? null;
            return [
                'user_id' => (int)$row->user_id,
                'email' => $user ? $user->email : null,
                'banned' => $user ? (int)$user->banned : null,
                'distinct_ips' => (int)$row->distinct_ips,
                'pulls' => (int)$row->pulls,
                'last_at' => (int)$row->last_at,
            ];
        })->values();
        return response([
            'data' => $data,
            'hours' => $hours,
        ]);
    }
}
