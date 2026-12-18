<?php

namespace App\Services\Audit;

use App\Models\AdminAuditLog;
use Illuminate\Http\Request;

/**
 * Writes one v2_admin_audit_log row per non-GET admin API request.
 *
 * Called from the "log" route middleware (App\Http\Middleware\RequestLog) that
 * every admin route group uses, after the response has been produced, so the
 * status code is known. Logging must never break the request: all errors are
 * swallowed in handle().
 */
class AdminAuditLogger
{
    const AUDITED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    const MAX_PARAMS_BYTES = 60000;

    public static function shouldAudit(Request $request): bool
    {
        return in_array(strtoupper($request->method()), self::AUDITED_METHODS, true);
    }

    /** Snapshot of the request input taken BEFORE the controller runs. */
    public static function snapshot(Request $request): ?array
    {
        try {
            if (!self::shouldAudit($request)) {
                return null;
            }
            $input = $request->all();
            unset($input['user']); // merged by the admin middleware, not request data
            return $input;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Entry point used by the middleware; never throws. */
    public static function handle(Request $request, $response, ?array $input): void
    {
        if ($input === null) {
            return;
        }
        try {
            app(static::class)->record($request, $response, $input);
        } catch (\Throwable $e) {
            // never break an admin request because of audit logging
        }
    }

    public function record(Request $request, $response, array $input): void
    {
        $admin = $request->input('user');
        $adminId = is_array($admin) && isset($admin['id']) ? (int)$admin['id'] : 0;
        $adminEmail = is_array($admin) && isset($admin['email']) && is_string($admin['email']) ? $admin['email'] : '';

        $securePath = self::securePath();
        $path = self::sanitizePath($request->path(), $securePath);
        $params = ParamMasker::mask($input, [$securePath]);
        [$targetType, $targetId] = self::target($path, $input);
        if ($targetId !== null && strlen($securePath) >= 6) {
            $targetId = str_ireplace($securePath, '{admin}', $targetId);
        }

        $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            $json = '{}';
        }
        if (strlen($json) > self::MAX_PARAMS_BYTES) {
            $json = json_encode([
                '__truncated__' => strlen($json) . ' bytes',
                'preview' => mb_strcut($json, 0, 2000, 'UTF-8'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $statusCode = is_object($response) && method_exists($response, 'getStatusCode') ? (int)$response->getStatusCode() : 0;
        $userAgent = (string)$request->header('User-Agent', '');

        AdminAuditLog::insert([
            'admin_id' => $adminId,
            'admin_email' => mb_substr($adminEmail, 0, 64),
            'method' => strtoupper(substr($request->method(), 0, 10)),
            'path' => mb_substr($path, 0, 255),
            'action' => mb_substr(self::actionName($request), 0, 128),
            'target_type' => $targetType,
            'target_id' => $targetId,
            'params' => $json,
            'ip' => mb_substr((string)$request->ip(), 0, 64),
            'user_agent' => $userAgent === '' ? null : mb_substr(mb_convert_encoding($userAgent, 'UTF-8', 'UTF-8'), 0, 255),
            'status_code' => max(0, min(65535, $statusCode)),
            'created_at' => time(),
        ]);
    }

    public static function securePath(): string
    {
        return (string)config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
    }

    /** "api/v1/<secure_path>/user/update" -> "api/v1/{admin}/user/update" */
    public static function sanitizePath(string $path, string $securePath): string
    {
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as $i => $segment) {
            if ($securePath !== '' && strcasecmp(rawurldecode($segment), $securePath) === 0) {
                $segments[$i] = '{admin}';
            }
        }
        $path = implode('/', $segments);
        if (strlen($securePath) >= 6) {
            $path = str_ireplace($securePath, '{admin}', $path);
        }
        return $path;
    }

    public static function actionName(Request $request): string
    {
        $route = $request->route();
        if (!$route || !method_exists($route, 'getActionName')) {
            return '';
        }
        $action = (string)$route->getActionName();
        foreach (['App\\Http\\Controllers\\V1\\Admin\\', 'App\\Http\\Controllers\\'] as $prefix) {
            if (strpos($action, $prefix) === 0) {
                return substr($action, strlen($prefix));
            }
        }
        return $action;
    }

    /**
     * Derive what the operation touched: trade_no -> order, user_id -> user,
     * id -> resource taken from the path ("{admin}/server/vmess/update" -> server.vmess).
     */
    public static function target(string $path, array $input): array
    {
        $candidates = [
            'trade_no' => 'order',
            'user_id' => 'user',
            'id' => null,
        ];
        foreach ($candidates as $key => $type) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (!is_scalar($value) || (string)$value === '' || is_bool($value)) {
                continue;
            }
            if ($type === null) {
                $type = self::resourceFromPath($path);
            }
            return [$type === null ? null : mb_substr($type, 0, 64), mb_substr((string)$value, 0, 64)];
        }
        return [null, null];
    }

    private static function resourceFromPath(string $path): ?string
    {
        $segments = explode('/', $path);
        $pos = array_search('{admin}', $segments, true);
        if ($pos === false) {
            // e.g. api/v1/staff/user/update
            $pos = 2;
        }
        $resource = array_slice($segments, $pos + 1, -1);
        if (!$resource) {
            return null;
        }
        return implode('.', $resource);
    }
}
