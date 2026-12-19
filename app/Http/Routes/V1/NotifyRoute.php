<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "notify": user notification preferences; admin outgoing webhooks.
 */
class NotifyRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user/ext/notify',
            'middleware' => 'user',
        ], function ($router) {
            $router->get('/prefs', 'V1\\User\\NotifyController@fetch');
            $router->post('/prefs', 'V1\\User\\NotifyController@save');
        });

        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/webhook/events', 'V1\\Admin\\WebhookController@events');
            $router->get('/ext/webhook/fetch', 'V1\\Admin\\WebhookController@fetch');
            $router->post('/ext/webhook/save', 'V1\\Admin\\WebhookController@save');
            $router->post('/ext/webhook/delete', 'V1\\Admin\\WebhookController@delete');
            $router->post('/ext/webhook/test', 'V1\\Admin\\WebhookController@test');
            $router->get('/ext/webhook/deliveries', 'V1\\Admin\\WebhookController@deliveries');
            $router->get('/ext/webhook/delivery', 'V1\\Admin\\WebhookController@delivery');
            $router->post('/ext/webhook/redeliver', 'V1\\Admin\\WebhookController@redeliver');
        });
    }
}
