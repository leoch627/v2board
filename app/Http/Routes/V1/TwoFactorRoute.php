<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/** Two-factor authentication (TOTP). See app/Ext/TwoFactor. */
class TwoFactorRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'passport/auth/2fa'
        ], function ($router) {
            $router->post('/verify', 'V1\\Passport\\TwoFactorController@verify');
        });

        $router->group([
            'prefix' => 'user/ext/2fa',
            'middleware' => 'user'
        ], function ($router) {
            $router->get('/status', 'V1\\User\\TwoFactorController@status');
            $router->post('/setup', 'V1\\User\\TwoFactorController@setup');
            $router->post('/enable', 'V1\\User\\TwoFactorController@enable');
            $router->post('/disable', 'V1\\User\\TwoFactorController@disable');
            $router->post('/recovery_codes', 'V1\\User\\TwoFactorController@recoveryCodes');
        });

        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            // the admin's own 2FA (allowed while "force 2FA for admins" blocks everything else)
            $router->get('/ext/2fa/self/status', 'V1\\User\\TwoFactorController@status');
            $router->post('/ext/2fa/self/setup', 'V1\\User\\TwoFactorController@setup');
            $router->post('/ext/2fa/self/enable', 'V1\\User\\TwoFactorController@enable');
            $router->post('/ext/2fa/self/disable', 'V1\\User\\TwoFactorController@disable');
            $router->post('/ext/2fa/self/recovery_codes', 'V1\\User\\TwoFactorController@recoveryCodes');
            // other users
            $router->get('/ext/2fa/fetch', 'V1\\Admin\\TwoFactorController@fetch');
            $router->post('/ext/2fa/reset', 'V1\\Admin\\TwoFactorController@reset');
        });
    }
}
