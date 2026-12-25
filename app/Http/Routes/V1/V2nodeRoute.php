<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/** Area "v2node": one-click deploy command page, and the public package mirror nodes install from. */
class V2nodeRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/v2node/deploy', 'V1\\Admin\\V2nodeDeployController@fetch');
        });
        // 节点直接从面板下载部署脚本和 Release 包，不登录
        $router->group(['prefix' => 'guest/v2node'], function ($router) {
            $router->get('/deploy.sh', 'V1\\Guest\\V2nodePackageController@script');
            $router->get('/latest', 'V1\\Guest\\V2nodePackageController@latest');
            $router->get('/{tag}/{asset}', 'V1\\Guest\\V2nodePackageController@package');
        });
    }
}
