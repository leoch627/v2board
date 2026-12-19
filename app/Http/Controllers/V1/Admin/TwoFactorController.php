<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\TwoFactor\TwoFactorService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserTwoFactor;
use Illuminate\Http\Request;

/** Admin view of users' 2FA state (middleware: admin, log). Never returns secrets. */
class TwoFactorController extends Controller
{
    /** GET /ext/2fa/fetch?keyword=<user id or email part>&current=1&pageSize=20 — users with 2FA on */
    public function fetch(Request $request)
    {
        $keyword = $request->input('keyword');
        $keyword = is_string($keyword) ? trim($keyword) : '';
        if (mb_strlen($keyword) > 128) {
            abort(422, '关键词过长');
        }
        $current = max(1, (int)(is_scalar($request->input('current')) ? $request->input('current') : 1));
        $pageSize = min(100, max(1, (int)(is_scalar($request->input('pageSize')) ? $request->input('pageSize') : 20)));

        $builder = UserTwoFactor::query()
            ->join('v2_user', 'v2_user.id', '=', 'v2_user_two_factor.user_id')
            ->where('v2_user_two_factor.enabled', 1)
            ->select([
                'v2_user_two_factor.user_id', 'v2_user.email', 'v2_user.is_admin',
                'v2_user_two_factor.enabled_at',
            ]);
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '\\%_') . '%';
            $builder->where(function ($q) use ($keyword, $like) {
                if (ctype_digit($keyword)) {
                    $q->orWhere('v2_user_two_factor.user_id', (int)$keyword);
                }
                $q->orWhere('v2_user.email', 'like', $like);
            });
        }
        $total = (clone $builder)->count();
        $list = $builder->orderBy('v2_user_two_factor.enabled_at', 'DESC')
            ->forPage($current, $pageSize)
            ->get()
            ->map(function ($row) {
                return [
                    'user_id' => (int)$row->user_id,
                    'email' => $row->email,
                    'is_admin' => (int)$row->is_admin,
                    'enabled_at' => $row->enabled_at === null ? null : (int)$row->enabled_at,
                ];
            });
        return response(['data' => [
            'list' => $list,
            'total' => $total,
            'admin_forced' => TwoFactorService::adminForced(),
        ]]);
    }

    /** POST /ext/2fa/reset  user_id — removes the user's 2FA so they can log in with the password alone */
    public function reset(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|min:1']);
        $user = User::find((int)$request->input('user_id'));
        if (!$user) {
            abort(404, '用户不存在');
        }
        if (!TwoFactorService::reset((int)$user->id)) {
            abort(404, '该用户未开启两步验证');
        }
        return response(['data' => true]);
    }
}
