<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "audit": admin operation audit log, subscription access log.
 */
class AuditRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/audit/log/fetch', 'V1\\Admin\\AuditLogController@fetch');
            $router->get('/ext/audit/log/detail', 'V1\\Admin\\AuditLogController@detail');
            $router->get('/ext/audit/log/export', 'V1\\Admin\\AuditLogController@export');
            $router->get('/ext/audit/sub-log/fetch', 'V1\\Admin\\SubscribeLogController@fetch');
            $router->get('/ext/audit/sub-log/suspicious', 'V1\\Admin\\SubscribeLogController@suspicious');
        });
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user',
        ], function ($router) {
            $router->get('/ext/subscribe-log/fetch', 'V1\\User\\SubscribeLogController@fetch');
        });
    }
}
