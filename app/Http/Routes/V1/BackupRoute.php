<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

/**
 * Area "backup": read-only status of php artisan v2board:backup for the admin panel.
 */
class BackupRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('/ext/backup/status', 'V1\\Admin\\BackupController@status');
        });
    }
}
