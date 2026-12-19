<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "nodes": node monitoring / alerts, per-user per-node traffic, bulk edit and import/export.
 * (The node load report itself is UniProxyController@status under /server/UniProxy/status.)
 */
class NodesRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/nodes/overview', 'V1\\Admin\\NodesController@overview');
            $router->get('/ext/nodes/load', 'V1\\Admin\\NodesController@load');
            $router->get('/ext/nodes/traffic', 'V1\\Admin\\NodesController@traffic');
            $router->get('/ext/nodes/top-users', 'V1\\Admin\\NodesController@topUsers');
            $router->post('/ext/nodes/mute', 'V1\\Admin\\NodesController@mute');
            $router->post('/ext/nodes/thresholds', 'V1\\Admin\\NodesController@thresholds');
            $router->post('/ext/nodes/check', 'V1\\Admin\\NodesController@check');
            $router->get('/ext/nodes/user-traffic', 'V1\\Admin\\NodesController@userTraffic');
            $router->post('/ext/nodes/bulk-update', 'V1\\Admin\\NodesController@bulkUpdate');
            $router->post('/ext/nodes/export', 'V1\\Admin\\NodesController@export');
            $router->post('/ext/nodes/import', 'V1\\Admin\\NodesController@import');
        });
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user',
        ], function ($router) {
            $router->get('/ext/node-traffic/fetch', 'V1\\User\\NodeTrafficController@fetch');
        });
    }
}
