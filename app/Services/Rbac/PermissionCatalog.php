<?php

namespace App\Services\Rbac;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Permission catalog of the admin API, derived at runtime from the route table
 * (area: rbac), so admin endpoints added by other features are covered
 * automatically.
 *
 * Every route that runs the `admin` middleware maps to one permission
 * "<resource>.<level>":
 *   - resource: first path segment after the secure path (user, order, server, ...);
 *     for extension routes "ext/<area>/..." it is "ext.<area>" (ext.audit, ext.oauth, ...)
 *   - level: "read" for GET routes and actions whose name starts with "fetch",
 *     "write" for everything else
 *
 * Overrides, in order of precedence:
 *   1. the route action key 'rbac', e.g.
 *        $router->post('/ext/foo/preview', ['uses' => 'V1\\Admin\\FooController@preview', 'rbac' => 'ext.foo.read']);
 *      use 'any' for endpoints every admin may call (only for harmless self-info);
 *   2. self::OVERRIDES below for core routes ("METHOD path" => permission).
 *
 * Horizon's dashboard routes (horizon.path, admin middleware) map to system.read/write.
 * A route that cannot be mapped (outside the secure path, route parameters in
 * the resource, malformed override) is "uncatalogued" and DENIED to
 * role-limited admins. Super admins are never checked.
 *
 * Grants: "<resource>.read", "<resource>.write", "<resource>.*", or "*".
 * "*" never covers SENSITIVE resources: those must be granted by name.
 */
class PermissionCatalog
{
    const ANY = 'any';

    /** Resources a global "*" grant does not cover (settings, payment config, roles, ...). */
    const SENSITIVE = ['config', 'payment', 'theme', 'system', 'ext.settings', 'ext.rbac', 'ext.webhook', 'ext.backup', 'ext.2fa', 'ext.v2node'];

    /** Read/write classification overrides for core routes. */
    const OVERRIDES = [
        'POST order/detail' => 'order.read',
        'POST payment/getPaymentForm' => 'payment.read',
        'POST theme/getThemeConfig' => 'theme.read',
        'POST user/dumpCSV' => 'user.read',
    ];

    const LABELS = [
        'config' => '系统配置',
        'plan' => '订阅计划',
        'server' => '节点管理',
        'order' => '订单',
        'user' => '用户',
        'stat' => '统计',
        'notice' => '公告',
        'ticket' => '工单',
        'coupon' => '优惠券',
        'giftcard' => '礼品卡',
        'knowledge' => '知识库',
        'payment' => '支付配置',
        'system' => '系统状态 / 队列 / 日志',
        'theme' => '主题',
        'ext.settings' => '扩展设置',
        'ext.rbac' => '角色与权限',
        'ext.audit' => '审计日志',
        'ext.oauth' => '第三方登录绑定',
        'ext.bulk' => '批量用户操作',
        'ext.finance' => '财务',
    ];

    const PERMISSION_PATTERN = '/^(\*|[a-z0-9_]+(\.[a-z0-9_]+)*\.(read|write|\*))$/';

    public static function adminPrefix(): string
    {
        return trim((string)config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))), '/');
    }

    public static function isAdminRoute(Route $route): bool
    {
        // action middleware only: gatherMiddleware() would instantiate every controller
        return in_array('admin', (array)$route->middleware(), true);
    }

    public static function method(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        return $methods[0] ?? 'GET';
    }

    /** Path below the secure admin prefix ("user/fetch"), or null when the route is not under it. */
    public static function relativePath(Route $route): ?string
    {
        $uri = trim($route->uri(), '/');
        foreach (['api/v1/', 'api/v2/'] as $api) {
            $prefix = $api . self::adminPrefix() . '/';
            if (strpos($uri, $prefix) === 0) {
                $rest = trim(substr($uri, strlen($prefix)), '/');
                return $rest === '' ? null : $rest;
            }
        }
        return null;
    }

    /**
     * Catalog entry for one route: [method, path, resource, level, permission],
     * permission 'any' for routes open to all admins, or null when uncatalogued.
     */
    public static function forRoute(Route $route): ?array
    {
        $path = self::relativePath($route);
        $method = self::method($route);
        if ($path === null) {
            // Horizon dashboard (config horizon.path, middleware admin): queue monitor => system
            $horizon = trim((string)config('horizon.path', 'horizon'), '/');
            $uri = trim($route->uri(), '/');
            if ($horizon !== '' && ($uri === $horizon || strpos($uri, $horizon . '/') === 0)) {
                $level = $method === 'GET' ? 'read' : 'write';
                return ['method' => $method, 'path' => $uri, 'resource' => 'system', 'level' => $level, 'permission' => 'system.' . $level];
            }
            return null;
        }
        $declared = $route->getAction('rbac');
        if ($declared === null) {
            $declared = self::OVERRIDES[$method . ' ' . $path] ?? null;
        }
        if ($declared !== null) {
            if ($declared === self::ANY) {
                return ['method' => $method, 'path' => $path, 'resource' => null, 'level' => null, 'permission' => self::ANY];
            }
            if (!is_string($declared) || !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*\.(read|write)$/', $declared)) {
                return null;
            }
            [$resource, $level] = self::split($declared);
            return ['method' => $method, 'path' => $path, 'resource' => $resource, 'level' => $level, 'permission' => $declared];
        }

        $segments = explode('/', $path);
        if ($segments[0] === 'ext') {
            if (count($segments) < 3) return null;
            $resourceParts = ['ext', $segments[1]];
            $actionParts = array_slice($segments, 2);
        } else {
            if (count($segments) < 2) return null;
            $resourceParts = [$segments[0]];
            $actionParts = array_slice($segments, 1);
        }
        $resourceParts = array_map(function ($p) {
            return strtolower(str_replace('-', '_', $p));
        }, $resourceParts);
        foreach ($resourceParts as $part) {
            if (!preg_match('/^[a-z0-9_]+$/', $part)) return null; // route parameters etc.
        }
        $resource = implode('.', $resourceParts);
        $action = (string)end($actionParts);
        $level = ($method === 'GET' || stripos($action, 'fetch') === 0) ? 'read' : 'write';
        return ['method' => $method, 'path' => $path, 'resource' => $resource, 'level' => $level, 'permission' => $resource . '.' . $level];
    }

    /** "ext.audit.read" => ["ext.audit", "read"] */
    public static function split(string $permission): array
    {
        $pos = strrpos($permission, '.');
        if ($pos === false) return [$permission, ''];
        return [substr($permission, 0, $pos), substr($permission, $pos + 1)];
    }

    public static function isSensitive(string $resource): bool
    {
        foreach (self::SENSITIVE as $sensitive) {
            if ($resource === $sensitive || strpos($resource, $sensitive . '.') === 0) return true;
        }
        return false;
    }

    /** All admin route entries (catalogued or not). */
    public static function entries(): array
    {
        $entries = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (!self::isAdminRoute($route)) continue;
            $entry = self::forRoute($route);
            $entries[] = $entry ?: ['method' => self::method($route), 'path' => $route->uri(), 'resource' => null, 'level' => null, 'permission' => null];
        }
        return $entries;
    }

    /**
     * Catalog grouped by resource, for the admin UI:
     * ['resources' => [[resource, label, sensitive, permissions => [[key, level, routes]]]],
     *  'any' => [routes], 'uncatalogued' => [routes]]
     * The secure path is never part of the output.
     */
    public static function build(): array
    {
        $resources = [];
        $any = [];
        $uncatalogued = [];
        foreach (self::entries() as $entry) {
            if ($entry['permission'] === null) {
                $uncatalogued[] = $entry['method'] . ' ' . self::scrub($entry['path']);
                continue;
            }
            $route = $entry['method'] . ' ' . $entry['path'];
            if ($entry['permission'] === self::ANY) {
                $any[] = $route;
                continue;
            }
            $res = $entry['resource'];
            if (!isset($resources[$res])) {
                $resources[$res] = [
                    'resource' => $res,
                    'label' => self::LABELS[$res] ?? $res,
                    'sensitive' => self::isSensitive($res),
                    'permissions' => [],
                ];
            }
            $resources[$res]['permissions'][$entry['level']][] = $route;
        }
        $out = [];
        foreach ($resources as $res => $item) {
            $perms = [];
            foreach (['read', 'write'] as $level) {
                if (empty($item['permissions'][$level])) continue;
                $routes = array_values(array_unique($item['permissions'][$level]));
                sort($routes);
                $perms[] = ['key' => $res . '.' . $level, 'level' => $level, 'routes' => $routes];
            }
            $item['permissions'] = $perms;
            $out[] = $item;
        }
        usort($out, function ($a, $b) {
            $ea = strpos($a['resource'], 'ext.') === 0;
            $eb = strpos($b['resource'], 'ext.') === 0;
            return [$ea, $a['resource']] <=> [$eb, $b['resource']];
        });
        sort($any);
        sort($uncatalogued);
        return ['resources' => $out, 'any' => array_values(array_unique($any)), 'uncatalogued' => array_values(array_unique($uncatalogued))];
    }

    /** Replaces the secure path segment by {admin} (never expose it). */
    public static function scrub(string $uri): string
    {
        $segments = explode('/', $uri);
        foreach ($segments as $i => $segment) {
            if ($segment === self::adminPrefix()) $segments[$i] = '{admin}';
        }
        return implode('/', $segments);
    }

    /** Resource names present in the catalog. */
    public static function resourceNames(): array
    {
        return array_map(function ($r) {
            return $r['resource'];
        }, self::build()['resources']);
    }
}
