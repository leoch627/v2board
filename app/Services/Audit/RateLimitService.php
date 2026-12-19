<?php

namespace App\Services\Audit;

use App\Ext\Settings\RateLimitSettings;
use App\Services\AuthService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Configurable, scene based rate limiting (fixed window, Laravel RateLimiter on
 * the default cache store = redis in production).
 *
 * Scenes are matched by the route's controller action, so customised paths
 * (e.g. v2board.subscribe_path) are covered and closure routes such as the
 * node endpoints /api/v1/server/* and /api/v2/server/* can never match.
 *
 * Client IP = $request->ip(), the same source the rest of the app uses. The
 * app does not trust any proxy by default (App\Http\Middleware\TrustProxies has
 * no proxies and there is no config/trustedproxy.php), so this is REMOTE_ADDR.
 */
class RateLimitService
{
    const MESSAGE = '请求过于频繁，请稍后再试';

    /** controller action (relative to App\Http\Controllers\) => scene */
    const ACTIONS = [
        'V1\\Passport\\AuthController@login' => 'login',
        'V1\\Passport\\AuthController@register' => 'register',
        'V1\\Passport\\AuthController@forget' => 'forget',
        'V1\\Passport\\AuthController@getQuickLoginUrl' => 'quick_login',
        'V1\\Passport\\AuthController@token2Login' => 'quick_login',
        'V1\\Passport\\CommController@sendEmailVerify' => 'email_verify',
        'V1\\Passport\\CommController@pv' => 'public',
        'V1\\Guest\\CommController@config' => 'public',
        'V1\\Client\\ClientController@subscribe' => 'subscribe',
        'V1\\User\\OrderController@save' => 'order',
        'V1\\User\\OrderController@checkout' => 'order',
        'V1\\User\\TicketController@save' => 'ticket',
        'V1\\User\\TicketController@reply' => 'ticket',
        'V1\\User\\UserController@redeemgiftcard' => 'redeem',
        'V1\\User\\CouponController@check' => 'redeem',
        'V1\\User\\UserController@getQuickLoginUrl' => 'quick_login',
    ];

    const CONTROLLER_NAMESPACE = 'App\\Http\\Controllers\\';

    /** Scene for the current request, or null when it is not rate limited. */
    public static function sceneFor(Request $request): ?string
    {
        $path = strtolower(trim($request->path(), '/'));
        if (strpos($path, 'api/v1/server/') === 0 || strpos($path, 'api/v2/server/') === 0
            || $path === 'api/v1/server' || $path === 'api/v2/server') {
            return null; // node <-> panel communication is never limited
        }
        $route = $request->route();
        if (!$route || !method_exists($route, 'getActionName')) {
            return null;
        }
        $action = $route->getActionName();
        if (strpos($action, self::CONTROLLER_NAMESPACE) !== 0) {
            return null;
        }
        return self::ACTIONS[substr($action, strlen(self::CONTROLLER_NAMESPACE))] ?? null;
    }

    /**
     * Count the request. Returns the number of seconds to wait (Retry-After)
     * when the request must be rejected, null when it may pass.
     */
    public static function hitRequest(Request $request): ?int
    {
        $scene = self::sceneFor($request);
        if ($scene === null) {
            return null;
        }
        if (!(int)RateLimitSettings::value('rate_limit_enable')) {
            return null;
        }
        $ip = (string)$request->ip();
        if ($ip !== '' && self::isWhitelisted($ip)) {
            return null;
        }
        $dims = [];
        foreach (array_keys(RateLimitSettings::SCENES[$scene][2]) as $dim) {
            $value = self::dimensionValue($request, $dim, $ip);
            if ($value !== null) {
                $dims[$dim] = $value;
            }
        }
        return self::attempt($scene, $dims);
    }

    /**
     * Generic entry point, usable by other features:
     * attempt('login', ['ip' => '1.2.3.4', 'email' => 'a@b.c']).
     * Dimensions whose max is 0 are skipped. Returns Retry-After seconds or null.
     */
    public static function attempt(string $scene, array $dims): ?int
    {
        if (!isset(RateLimitSettings::SCENES[$scene]) || !$dims) {
            return null;
        }
        $window = max(1, (int)RateLimitSettings::value("rate_limit_{$scene}_window")) * 60;
        /** @var RateLimiter $limiter */
        $limiter = app(RateLimiter::class);
        $checks = [];
        foreach ($dims as $dim => $value) {
            $max = (int)RateLimitSettings::value("rate_limit_{$scene}_{$dim}");
            if ($max <= 0) {
                continue;
            }
            $key = 'v2ext_rl:' . $scene . ':' . $dim . ':' . sha1((string)$value);
            if ($limiter->tooManyAttempts($key, $max)) {
                $retry = max(1, (int)$limiter->availableIn($key));
                return min($retry, $window);
            }
            $checks[] = $key;
        }
        foreach ($checks as $key) {
            $limiter->hit($key, $window);
        }
        return null;
    }

    public static function tooManyResponse(int $retryAfter)
    {
        return response()->json(['message' => self::MESSAGE], 429, [
            'Retry-After' => (string)$retryAfter,
        ]);
    }

    private static function dimensionValue(Request $request, string $dim, string $ip): ?string
    {
        switch ($dim) {
            case 'ip':
                if ($ip === '') {
                    return null;
                }
                if ((int)RateLimitSettings::value('rate_limit_skip_private_ip') && self::isPrivateIp($ip)) {
                    return null;
                }
                return $ip;
            case 'email':
                $email = $request->input('email');
                if (!is_string($email) || trim($email) === '') {
                    return null; // non-string input fails validation later anyway
                }
                return strtolower(trim($email));
            case 'token':
                $token = $request->input('token');
                return is_string($token) && $token !== '' ? $token : null;
            case 'user':
                $auth = $request->input('auth_data') ?? $request->header('authorization');
                if (!is_string($auth) || $auth === '') {
                    return null;
                }
                // result is cached by AuthService, the "user" middleware reuses it
                $user = AuthService::decryptAuthData($auth);
                return is_array($user) && isset($user['id']) ? (string)$user['id'] : null;
        }
        return null;
    }

    public static function isPrivateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function isWhitelisted(string $ip): bool
    {
        $raw = RateLimitSettings::value('rate_limit_whitelist');
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }
        $list = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw)), 'strlen'));
        if (!$list) {
            return false;
        }
        try {
            return IpUtils::checkIp($ip, $list);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
