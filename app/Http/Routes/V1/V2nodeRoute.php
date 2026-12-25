<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/** 节点直接从面板下载 v2node 部署脚本和 Release 包，不登录，不含任何密钥。 */
class V2nodeRoute
{
    public function map(Registrar $router)
    {
        $router->group(['prefix' => 'guest/v2node'], function ($router) {
            $router->get('/deploy.sh', 'V1\\Guest\\V2nodePackageController@script');
            $router->get('/latest', 'V1\\Guest\\V2nodePackageController@latest');
            $router->get('/{tag}/{asset}', 'V1\\Guest\\V2nodePackageController@package');
        });
    }
}
