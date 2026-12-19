<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use Closure;

class Admin
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');
        if (!$authorization) abort(403, '未登录或登陆已过期');

        $user = AuthService::decryptAuthData($authorization);
        if (!$user || !$user['is_admin']) abort(403, '未登录或登陆已过期');
        \App\Ext\TwoFactor\AdminGuard::check($request, $user); // ext/auth: force 2FA for admins
        $request->merge([
            'user' => $user
        ]);
        // ext rbac: role-limited admins only reach permitted routes; super admins unaffected
        \App\Services\Rbac\RbacGuard::authorize($request, $user);
        return \App\Services\Rbac\RbacGuard::filterResponse($request, $next($request));
    }
}
