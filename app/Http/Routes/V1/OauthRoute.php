<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/** Third-party login / account binding (GitHub, Google, Telegram). See app/Ext/OAuth. */
class OauthRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'passport/oauth'
        ], function ($router) {
            $router->post('/telegram/callback', 'V1\\Passport\\OAuthController@telegram');
            $router->get('/{provider}/redirect', 'V1\\Passport\\OAuthController@redirect')->where('provider', 'github|google');
            $router->get('/{provider}/callback', 'V1\\Passport\\OAuthController@callback')->where('provider', 'github|google');
        });

        $router->group([
            'prefix' => 'user/ext/oauth',
            'middleware' => 'user'
        ], function ($router) {
            $router->get('/bindings', 'V1\\User\\OAuthController@bindings');
            $router->post('/bind_url', 'V1\\User\\OAuthController@bindUrl');
            $router->post('/telegram/bind', 'V1\\User\\OAuthController@bindTelegram');
            $router->post('/unbind', 'V1\\User\\OAuthController@unbind');
        });

        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/oauth/fetch', 'V1\\Admin\\OAuthController@fetch');
            $router->post('/ext/oauth/delete', 'V1\\Admin\\OAuthController@delete');
        });
    }
}
