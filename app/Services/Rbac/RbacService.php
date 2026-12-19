<?php

namespace App\Services\Rbac;

use App\Models\AdminRole;
use App\Models\AdminRoleUser;
use App\Utils\CacheKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Role resolution and permission matching (area: rbac).
 *
 * Model: an admin is a user with is_admin=1. Without a row in
 * v2_admin_role_user they are a SUPER admin (all routes, unchanged
 * behaviour). With a row they are a ROLE admin limited to the role's
 * permissions. A role that no longer exists grants nothing (never falls
 * back to super admin).
 */
class RbacService
{
    /**
     * @return array ['super' => bool, 'role_id' => ?int, 'role_name' => ?string, 'permissions' => string[]]
     */
    public static function context(int $userId): array
    {
        try {
            $assignment = AdminRoleUser::find($userId);
        } catch (QueryException $e) {
            // schema not applied yet (php artisan v2board:update pending): no role can exist
            if (self::isMissingTable($e)) {
                return self::superContext();
            }
            throw $e;
        }
        if (!$assignment) {
            return self::superContext();
        }
        $role = AdminRole::find($assignment->role_id);
        return [
            'super' => false,
            'role_id' => (int)$assignment->role_id,
            'role_name' => $role ? $role->name : null,
            'permissions' => $role ? $role->permissionList() : [],
        ];
    }

    private static function superContext(): array
    {
        return ['super' => true, 'role_id' => null, 'role_name' => null, 'permissions' => []];
    }

    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '42S02' || stripos($e->getMessage(), "doesn't exist") !== false;
    }

    /** Does the grant list allow the concrete permission "<resource>.<read|write>"? */
    public static function grants(array $granted, string $permission): bool
    {
        if (in_array($permission, $granted, true)) return true;
        [$resource] = PermissionCatalog::split($permission);
        if (in_array($resource . '.*', $granted, true)) return true;
        if (in_array('*', $granted, true) && !PermissionCatalog::isSensitive($resource)) return true;
        return false;
    }

    /** Is every grant in $wanted also held by $actor? (used to stop role admins from granting more than they have) */
    public static function covers(array $actor, array $wanted): bool
    {
        foreach ($wanted as $grant) {
            if (!self::coversOne($actor, (string)$grant)) return false;
        }
        return true;
    }

    private static function coversOne(array $actor, string $grant): bool
    {
        if ($grant === '*') return in_array('*', $actor, true);
        [$resource, $level] = PermissionCatalog::split($grant);
        if ($level === '*') {
            return in_array($grant, $actor, true)
                || (in_array('*', $actor, true) && !PermissionCatalog::isSensitive($resource));
        }
        return self::grants($actor, $grant);
    }

    /**
     * Normalises and validates a permission list for a role.
     * Unknown resources are rejected unless they were already stored on the role
     * (e.g. a preset that names a feature which is not installed).
     *
     * @return array [string[] $permissions, string[] $errors]
     */
    public static function normalize($permissions, array $previous = []): array
    {
        if ($permissions === null || $permissions === '') $permissions = [];
        if (!is_array($permissions)) return [[], ['permissions 必须是数组']];
        $known = PermissionCatalog::resourceNames();
        $out = [];
        $errors = [];
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !preg_match(PermissionCatalog::PERMISSION_PATTERN, $permission)) {
                $errors[] = '权限格式不正确：' . (is_scalar($permission) ? (string)$permission : gettype($permission));
                continue;
            }
            if ($permission !== '*') {
                [$resource] = PermissionCatalog::split($permission);
                if (!in_array($resource, $known, true) && !in_array($permission, $previous, true)) {
                    $errors[] = '未知权限：' . $permission;
                    continue;
                }
            }
            $out[$permission] = true;
        }
        $list = array_keys($out);
        sort($list);
        return [$list, $errors];
    }

    /**
     * Drops the cached decrypted auth data of the user's sessions (AuthService caches
     * id/email/is_admin for an hour), so a change of is_admin applies at once
     * without logging the user out.
     */
    public static function refreshAuthCache(int $userId): void
    {
        $sessions = (array)Cache::get(CacheKey::get('USER_SESSIONS', $userId), []);
        foreach ($sessions as $meta) {
            if (is_array($meta) && isset($meta['auth_data']) && is_string($meta['auth_data'])) {
                Cache::forget($meta['auth_data']);
            }
        }
    }
}
