<?php

namespace App\Services\Rbac;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Enforcement for role-limited admins, called from the Admin middleware
 * (area: rbac). Super admins pass through untouched.
 *
 * Denials use HTTP 401, not 403: the compiled admin bundle treats any 403 as
 * "session expired" and logs the admin out. The JSON body carries
 * {message, permission} and the header X-Rbac-Denied names the permission.
 */
class RbacGuard
{
    const DENY_STATUS = 401;
    const ATTRIBUTE = 'rbac';

    /** Core routes that act on one user by input "id". */
    const USER_TARGET_ROUTES = ['user/update', 'user/delUser', 'user/resetSecret', 'user/getUserInfoById', 'user/setInviteUser'];

    /** Core routes that select users with the admin filter format. */
    const USER_FILTER_ROUTES = ['user/fetch', 'user/dumpCSV', 'user/sendMail', 'user/ban', 'user/allDel'];

    /** Keys removed from every JSON response sent to a role admin. */
    const STRIPPED_KEYS = ['password', 'password_algo', 'password_salt'];

    public static function authorize(Request $request, array $user): array
    {
        $ctx = RbacService::context((int)$user['id']);
        $request->attributes->set(self::ATTRIBUTE, $ctx);
        if ($ctx['super']) return $ctx;

        $route = $request->route();
        $entry = $route ? PermissionCatalog::forRoute($route) : null;
        if (!$entry) {
            self::deny($request, $user, 'uncatalogued', '无权限：该接口未纳入权限目录');
        }
        if ($entry['permission'] !== PermissionCatalog::ANY
            && !RbacService::grants($ctx['permissions'], $entry['permission'])) {
            self::deny($request, $user, $entry['permission'], '无权限：需要 ' . $entry['permission']);
        }
        if ($entry['resource'] !== 'ext.rbac') {
            self::guardUserTargets($request, $user, $entry);
            self::scopeUserFilter($request, $user, $entry, $route);
        }
        return $ctx;
    }

    /** Context set by authorize() for the current request (super admin when absent). */
    public static function current(Request $request): array
    {
        $ctx = $request->attributes->get(self::ATTRIBUTE);
        return is_array($ctx) ? $ctx : ['super' => true, 'role_id' => null, 'role_name' => null, 'permissions' => []];
    }

    /** Role admins can never act on admin accounts nor make anyone an admin through user endpoints. */
    private static function guardUserTargets(Request $request, array $user, array $entry): void
    {
        $ids = [];
        if (in_array($entry['path'], self::USER_TARGET_ROUTES, true)) {
            $ids[] = $request->input('id');
        }
        if ($entry['level'] === 'write' || in_array($entry['path'], self::USER_TARGET_ROUTES, true)) {
            foreach (['user_id', 'user_ids'] as $key) {
                $value = $request->input($key);
                foreach ((array)$value as $v) $ids[] = $v;
            }
        }
        foreach ($ids as $id) {
            if ($id === null || $id === '') continue;
            if (!is_scalar($id)) self::deny($request, $user, $entry['permission'], '参数错误');
            $target = User::select(['id', 'is_admin', 'is_staff'])->find((int)$id);
            if ($target && $target->is_admin) {
                self::deny($request, $user, $entry['permission'], '无权限：不能操作管理员账号');
            }
        }
        if ($entry['path'] === 'user/update') {
            $target = User::select(['id', 'is_staff'])->find((int)$request->input('id'));
            if ((int)$request->input('is_admin', 0) !== 0) {
                self::deny($request, $user, $entry['permission'], '无权限：不能设置管理员');
            }
            if ($target && (int)$request->input('is_staff', $target->is_staff) !== (int)$target->is_staff) {
                self::deny($request, $user, $entry['permission'], '无权限：不能修改员工标记');
            }
        }
    }

    /** Filter-based user routes only ever see non-admin users for role admins. */
    private static function scopeUserFilter(Request $request, array $user, array $entry, $route): void
    {
        if (!in_array($entry['path'], self::USER_FILTER_ROUTES, true) && !$route->getAction('rbac_user_filter')) {
            return;
        }
        $filters = $request->input('filter');
        if ($filters === null || $filters === '') $filters = [];
        if (!is_array($filters)) self::deny($request, $user, $entry['permission'], '过滤参数有误');
        $filters = array_values($filters);
        $filters[] = ['key' => 'is_admin', 'condition' => '=', 'value' => '0'];
        $request->merge(['filter' => $filters]);
    }

    /** Removes password hashes from JSON responses sent to role admins. */
    public static function filterResponse(Request $request, $response)
    {
        if (self::current($request)['super']) return $response;
        if ($response instanceof JsonResponse) {
            $response->setData(self::strip($response->getData(true)));
            return $response;
        }
        if ($response instanceof Response
            && stripos((string)$response->headers->get('Content-Type'), 'application/json') !== false) {
            $data = json_decode((string)$response->getContent(), true);
            if (is_array($data)) {
                $response->setContent(json_encode(self::strip($data)));
            }
        }
        return $response;
    }

    private static function strip($data)
    {
        if (!is_array($data)) return $data;
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::STRIPPED_KEYS, true)) {
                unset($data[$key]);
                continue;
            }
            $data[$key] = self::strip($value);
        }
        return $data;
    }

    private static function deny(Request $request, array $user, ?string $permission, string $message): void
    {
        Log::warning('rbac denied', [
            'admin_id' => $user['id'] ?? null,
            'method' => $request->method(),
            'path' => $request->route() ? PermissionCatalog::relativePath($request->route()) : null,
            'permission' => $permission,
        ]);
        abort(response()->json(['message' => $message, 'permission' => $permission], self::DENY_STATUS, ['X-Rbac-Denied' => (string)$permission]));
    }
}
