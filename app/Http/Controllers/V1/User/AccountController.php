<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\Account\AccountDeletionService;
use App\Ext\Account\DataExportService;
use App\Ext\Account\OnlineDeviceService;
use App\Ext\Account\TwoFactorHook;
use App\Ext\Settings\AccountSettings;
use App\Http\Controllers\Controller;
use App\Models\AccountDeletion;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Account self-service (area: account): data export, deletion (#17), online devices (#18).
 * Routes: app/Http/Routes/V1/AccountRoute.php
 */
class AccountController extends Controller
{
    const PASSWORD_TRIES = 5;
    const PASSWORD_LOCK_SECONDS = 3600;

    private function currentUser(Request $request): User
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        return $user;
    }

    public function status(Request $request)
    {
        $user = $this->currentUser($request);
        $last = AccountDeletion::where('user_id', $user->id)->orderBy('id', 'DESC')->first();
        $twoFactor = false;
        try {
            $twoFactor = TwoFactorHook::required($user);
        } catch (\Throwable $e) {
            $twoFactor = true;
        }
        return response(['data' => [
            'export_enabled' => (bool)(int)AccountSettings::get('account_export_enable'),
            'delete_enabled' => AccountDeletionService::enabled(),
            'can_delete' => AccountDeletionService::enabled() && AccountDeletionService::canSelfDelete($user),
            'grace_days' => AccountDeletionService::graceDays(),
            'two_factor_required' => $twoFactor,
            'devices_enabled' => (bool)(int)AccountSettings::get('account_devices_enable'),
            'devices_logout_enabled' => (bool)(int)AccountSettings::get('account_devices_logout_enable'),
            'deletion' => $last ? [
                'status' => $last->status,
                'requested_at' => $last->requested_at,
                'execute_at' => $last->execute_at,
                'cancelled_at' => $last->cancelled_at,
                'cancel_reason' => $last->cancel_reason,
            ] : null,
        ]]);
    }

    public function export(Request $request)
    {
        if (!(int)AccountSettings::get('account_export_enable')) {
            abort(403, '数据导出未开启');
        }
        $user = $this->currentUser($request);
        $key = 'EXT_ACCOUNT_EXPORT_' . $user->id;
        if (!Cache::add($key, 1, 60)) {
            abort(429, '导出过于频繁，请一分钟后再试');
        }
        $data = (new DataExportService())->build($user);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return response($json, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="account-data-' . (int)$user->id . '-' . date('Ymd') . '.json"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(Request $request)
    {
        $request->validate([
            'password' => 'required|string|max:255',
            'code' => 'nullable|string|max:64',
            'confirm' => 'required|in:DELETE',
        ], [
            'confirm.*' => '请输入 DELETE 确认注销',
        ]);
        if (!AccountDeletionService::enabled()) {
            abort(403, '自助注销未开启，请联系客服');
        }
        $user = $this->currentUser($request);
        if (!AccountDeletionService::canSelfDelete($user)) {
            abort(403, '管理员或员工账户不能自助注销');
        }

        $lockKey = 'EXT_ACCOUNT_DELETE_PWD_' . $user->id;
        $tries = (int)Cache::get($lockKey, 0);
        if ($tries >= self::PASSWORD_TRIES) {
            abort(429, '密码错误次数过多，请一小时后再试');
        }
        if (!Helper::multiPasswordVerify($user->password_algo, $user->password_salt, (string)$request->input('password'), $user->password)) {
            Cache::put($lockKey, $tries + 1, self::PASSWORD_LOCK_SECONDS);
            abort(422, '密码错误');
        }
        try {
            $needCode = TwoFactorHook::required($user);
        } catch (\Throwable $e) {
            report($e);
            abort(500, '两步验证服务不可用，请稍后再试');
        }
        if ($needCode) {
            if (!$request->filled('code')) {
                return response(['message' => '请输入两步验证码', 'need_code' => true], 422);
            }
            try {
                $ok = TwoFactorHook::verify($user, (string)$request->input('code'));
            } catch (\Throwable $e) {
                report($e);
                abort(500, '两步验证服务不可用，请稍后再试');
            }
            if (!$ok) {
                Cache::put($lockKey, $tries + 1, self::PASSWORD_LOCK_SECONDS);
                return response(['message' => '两步验证码错误', 'need_code' => true], 422);
            }
        }
        Cache::forget($lockKey);

        $row = (new AccountDeletionService())->request($user, $request->ip());
        return response(['data' => [
            'status' => $row->status,
            'requested_at' => $row->requested_at,
            'execute_at' => $row->execute_at,
        ]]);
    }

    public function devices(Request $request)
    {
        if (!(int)AccountSettings::get('account_devices_enable')) {
            abort(403, '在线设备查看未开启');
        }
        $user = $this->currentUser($request);
        $data = (new OnlineDeviceService())->list((int)$user->id);
        $data['device_limit'] = $user->device_limit;
        $data['logout_enabled'] = (bool)(int)AccountSettings::get('account_devices_logout_enable');
        return response(['data' => $data]);
    }

    public function logoutDevices(Request $request)
    {
        $request->validate(['confirm' => 'required|in:1']);
        if (!(int)AccountSettings::get('account_devices_logout_enable')) {
            abort(403, '该功能未开启');
        }
        $user = $this->currentUser($request);
        if (!Cache::add('EXT_ACCOUNT_LOGOUT_DEVICES_' . $user->id, 1, 300)) {
            abort(429, '操作过于频繁，请 5 分钟后再试');
        }
        try {
            (new OnlineDeviceService())->logoutAll($user);
        } catch (\Throwable $e) {
            abort(500, __('Reset failed'));
        }
        return response(['data' => [
            'pull_interval' => (int)config('v2board.server_pull_interval', 60),
        ]]);
    }
}
