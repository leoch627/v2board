<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\TwoFactor\TwoFactorException;
use App\Ext\TwoFactor\TwoFactorService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Own 2FA management. Mounted twice: user/ext/2fa/* (middleware user) and
 * {secure_path}/ext/2fa/self/* (middleware admin; reachable while the
 * "force 2FA for admins" block is active so admins can enrol).
 */
class TwoFactorController extends Controller
{
    public function status(Request $request)
    {
        $user = $this->currentUser($request);
        $status = TwoFactorService::status($user);
        $status['admin_forced'] = (bool)$user->is_admin && TwoFactorService::adminForced();
        return response(['data' => $status]);
    }

    /** Returns {secret, uri, issuer, account}. The secret is shown only during enrolment. */
    public function setup(Request $request)
    {
        $user = $this->currentUser($request);
        return $this->run(function () use ($user) {
            return TwoFactorService::beginSetup($user);
        }, $request);
    }

    /** code -> {recovery_codes: [...]} (shown once) */
    public function enable(Request $request)
    {
        $code = $this->code($request);
        $user = $this->currentUser($request);
        return $this->run(function () use ($user, $code) {
            return ['recovery_codes' => TwoFactorService::confirmSetup($user, $code)];
        }, $request);
    }

    /** code (TOTP or recovery) + password */
    public function disable(Request $request)
    {
        $code = $this->code($request);
        $request->validate(['password' => 'required|string|max:255']);
        $user = $this->currentUser($request);
        return $this->run(function () use ($user, $code, $request) {
            TwoFactorService::disable($user, $code, $request->input('password'));
            return true;
        }, $request);
    }

    /** code -> {recovery_codes: [...]}; all previous recovery codes stop working */
    public function recoveryCodes(Request $request)
    {
        $code = $this->code($request);
        $user = $this->currentUser($request);
        return $this->run(function () use ($user, $code) {
            return ['recovery_codes' => TwoFactorService::regenerateRecoveryCodes($user, $code)];
        }, $request);
    }

    /** `code`, or `two_factor_code` (masked in the admin audit log). */
    private function code(Request $request): string
    {
        $field = $request->has('two_factor_code') ? 'two_factor_code' : 'code';
        $request->validate([$field => 'required|string|max:64']);
        return $request->input($field);
    }

    private function currentUser(Request $request): User
    {
        $user = User::find($request->input('user')['id'] ?? 0);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        return $user;
    }

    private function run(callable $fn, Request $request)
    {
        try {
            return response(['data' => $fn()])->header('Cache-Control', 'no-store');
        } catch (TwoFactorException $e) {
            return response(['message' => $e->getMessage(), 'reason' => $e->reason()], 400);
        }
    }
}
