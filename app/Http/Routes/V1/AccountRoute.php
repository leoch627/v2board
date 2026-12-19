<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "account": data export + self-service deletion (#17), online devices (#18),
 * ticket image attachments (#19). See app/Ext/Account and app/Ext/TicketAttachment.
 */
class AccountRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user/ext',
            'middleware' => 'user',
        ], function ($router) {
            $router->get('/account/status', 'V1\\User\\AccountController@status');
            $router->get('/account/export', 'V1\\User\\AccountController@export');
            $router->post('/account/delete', 'V1\\User\\AccountController@delete');
            $router->get('/account/devices', 'V1\\User\\AccountController@devices');
            $router->post('/account/devices/logout', 'V1\\User\\AccountController@logoutDevices');

            $router->post('/ticket-attachment/upload', 'V1\\User\\TicketAttachmentController@upload');
            $router->get('/ticket-attachment/fetch', 'V1\\User\\TicketAttachmentController@fetch');
            $router->get('/ticket-attachment/file', 'V1\\User\\TicketAttachmentController@file');
            $router->post('/ticket-attachment/delete', 'V1\\User\\TicketAttachmentController@delete');
        });

        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/account/deletion/fetch', 'V1\\Admin\\AccountDeletionController@fetch');
            $router->post('/ext/account/deletion/cancel', 'V1\\Admin\\AccountDeletionController@cancel');
            $router->post('/ext/account/deletion/execute', 'V1\\Admin\\AccountDeletionController@execute');

            $router->post('/ext/ticket-attachment/upload', 'V1\\Admin\\TicketAttachmentController@upload');
            $router->get('/ext/ticket-attachment/fetch', 'V1\\Admin\\TicketAttachmentController@fetch');
            $router->get('/ext/ticket-attachment/file', 'V1\\Admin\\TicketAttachmentController@file');
            $router->post('/ext/ticket-attachment/delete', 'V1\\Admin\\TicketAttachmentController@delete');
        });
    }
}
