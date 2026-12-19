<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserOAuth;
use Illuminate\Http\Request;

/** Admin view of third-party bindings (middleware: admin). */
class OAuthController extends Controller
{
    /**
     * GET /ext/oauth/fetch?keyword=&provider=&current=1&pageSize=20
     * keyword: user id, user email (partial), provider account id / username / email.
     */
    public function fetch(Request $request)
    {
        $keyword = $request->input('keyword');
        $keyword = is_string($keyword) ? trim($keyword) : '';
        if (mb_strlen($keyword) > 128) {
            abort(422, '关键词过长');
        }
        $provider = $request->input('provider');
        $current = max(1, (int)(is_scalar($request->input('current')) ? $request->input('current') : 1));
        $pageSize = min(100, max(1, (int)(is_scalar($request->input('pageSize')) ? $request->input('pageSize') : 20)));

        $builder = UserOAuth::query()
            ->leftJoin('v2_user', 'v2_user.id', '=', 'v2_user_oauth.user_id')
            ->select([
                'v2_user_oauth.id', 'v2_user_oauth.user_id', 'v2_user.email',
                'v2_user_oauth.provider', 'v2_user_oauth.provider_user_id',
                'v2_user_oauth.provider_username', 'v2_user_oauth.provider_email',
                'v2_user_oauth.created_at',
            ]);
        if (is_string($provider) && in_array($provider, ['github', 'google', 'telegram'], true)) {
            $builder->where('v2_user_oauth.provider', $provider);
        }
        $legacy = [];
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '\\%_') . '%';
            $builder->where(function ($q) use ($keyword, $like) {
                if (ctype_digit($keyword)) {
                    $q->orWhere('v2_user_oauth.user_id', (int)$keyword);
                }
                $q->orWhere('v2_user.email', 'like', $like)
                    ->orWhere('v2_user_oauth.provider_user_id', $keyword)
                    ->orWhere('v2_user_oauth.provider_username', 'like', $like)
                    ->orWhere('v2_user_oauth.provider_email', 'like', $like);
            });
            // Telegram bot bindings (v2_user.telegram_id) also allow Telegram login
            $legacy = User::whereNotNull('telegram_id')
                ->where(function ($q) use ($keyword, $like) {
                    if (ctype_digit($keyword)) {
                        $q->orWhere('id', (int)$keyword)->orWhere('telegram_id', (int)$keyword);
                    }
                    $q->orWhere('email', 'like', $like);
                })
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'email', 'telegram_id'])
                ->map(function ($u) {
                    return ['user_id' => $u->id, 'email' => $u->email, 'telegram_id' => (string)$u->telegram_id];
                })->values();
        }
        $total = (clone $builder)->count();
        $rows = $builder->orderBy('v2_user_oauth.id', 'DESC')
            ->forPage($current, $pageSize)
            ->get();
        // nested so that V2Ext.api (which unwraps "data") keeps total and legacy
        return response([
            'data' => [
                'list' => $rows,
                'total' => $total,
                'legacy' => $legacy,
            ],
        ]);
    }

    /** POST /ext/oauth/delete  id=<binding id>  |  user_id=<id>&legacy_telegram=1 */
    public function delete(Request $request)
    {
        $id = $request->input('id');
        if ($id !== null) {
            if (!is_scalar($id) || !ctype_digit((string)$id)) {
                abort(422, '参数错误');
            }
            $binding = UserOAuth::find((int)$id);
            if (!$binding) {
                abort(404, '绑定不存在');
            }
            $binding->delete();
            return response(['data' => true]);
        }
        $userId = $request->input('user_id');
        if ($request->input('legacy_telegram') && is_scalar($userId) && ctype_digit((string)$userId)) {
            $user = User::find((int)$userId);
            if (!$user) {
                abort(404, '用户不存在');
            }
            $user->telegram_id = null;
            $user->save();
            return response(['data' => true]);
        }
        abort(422, '参数错误');
    }
}
