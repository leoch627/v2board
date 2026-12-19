<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "rbac": admin roles & permissions, bulk user operations.
 * Permissions are derived from these paths (ext.rbac.*, ext.bulk.*), see App\Services\Rbac\PermissionCatalog.
 */
class RbacRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/rbac/me', ['uses' => 'V1\\Admin\\RbacController@me', 'rbac' => 'any']);
            $router->get('/ext/rbac/catalog', 'V1\\Admin\\RbacController@catalog');
            $router->get('/ext/rbac/role/fetch', 'V1\\Admin\\RbacController@roleFetch');
            $router->post('/ext/rbac/role/save', 'V1\\Admin\\RbacController@roleSave');
            $router->post('/ext/rbac/role/drop', 'V1\\Admin\\RbacController@roleDrop');
            $router->get('/ext/rbac/admin/fetch', 'V1\\Admin\\RbacController@adminFetch');
            $router->post('/ext/rbac/admin/assign', 'V1\\Admin\\RbacController@adminAssign');
            $router->post('/ext/rbac/admin/revoke', 'V1\\Admin\\RbacController@adminRevoke');

            $router->post('/ext/bulk/preview', ['uses' => 'V1\\Admin\\BulkUserController@preview', 'rbac' => 'ext.bulk.read', 'rbac_user_filter' => true]);
            $router->post('/ext/bulk/execute', ['uses' => 'V1\\Admin\\BulkUserController@execute', 'rbac_user_filter' => true]);
            $router->get('/ext/bulk/job/fetch', 'V1\\Admin\\BulkUserController@jobs');
            $router->get('/ext/bulk/job/detail', 'V1\\Admin\\BulkUserController@detail');
        });
    }
}
