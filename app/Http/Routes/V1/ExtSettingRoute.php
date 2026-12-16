<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

class ExtSettingRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/settings/fetch', 'V1\\Admin\\ExtSettingController@fetch');
            $router->post('/ext/settings/save', 'V1\\Admin\\ExtSettingController@save');
        });
    }
}
