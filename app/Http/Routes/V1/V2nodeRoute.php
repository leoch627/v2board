<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/** Area "v2node": one-click deploy command page. */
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
    }
}
