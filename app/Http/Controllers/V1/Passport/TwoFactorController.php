<?php

namespace App\Http\Controllers\V1\Passport;

use App\Ext\TwoFactor\TwoFactorException;
use App\Ext\TwoFactor\TwoFactorService;
use App\Http\Controllers\Controller;
use App\Services\AuthService;
use Illuminate\Http\Request;

/** Second step of a login for users with 2FA on (see AuthController::login / token2Login). */
class TwoFactorController extends Controller
{
    /** POST /passport/auth/2fa/verify  challenge, code -> the normal login response */
    public function verify(Request $request)
    {
        try {
            $user = TwoFactorService::completeChallenge($request->input('challenge'), $request->input('code'));
        } catch (TwoFactorException $e) {
            return response(['message' => $e->getMessage(), 'reason' => $e->reason()], 400);
        }
        $authService = new AuthService($user);
        return response([
            'data' => $authService->generateAuthData($request)
        ]);
    }
}
