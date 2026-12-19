<?php

namespace App\Ext\TwoFactor;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * "Force 2FA for admins": called by the admin middleware. Admins without 2FA
 * may only reach their own 2FA enrolment endpoints ({secure_path}/ext/2fa/self/*).
 * Answers 400 (not 403, which makes the admin bundle log out) with
 * two_factor_enrol_required so the admin ext module can open the enrol dialog.
 */
class AdminGuard
{
    public static function check(Request $request, array $user): void
    {
        if (!TwoFactorService::adminForced()) {
            return;
        }
        $secure = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        if (strpos($request->path(), 'api/v1/' . $secure . '/ext/2fa/self/') === 0) {
            return;
        }
        if (TwoFactorService::isEnabledForId((int)($user['id'] ?? 0))) {
            return;
        }
        throw new HttpResponseException(response([
            'message' => '站点要求管理员开启两步验证：请先在弹出的窗口（或扩展功能 → 两步验证）中完成绑定后再继续操作',
            'two_factor_enrol_required' => true,
        ], 400));
    }
}
