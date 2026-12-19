<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Backup\BackupService;
use App\Ext\Backup\DatabaseDumper;
use App\Ext\Settings\BackupSettings;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;

class BackupController extends Controller
{
    /** Last run, schedule and local copies. Never returns credentials. */
    public function status()
    {
        $dir = BackupSettings::localDir();
        return response([
            'data' => [
                'enabled' => (int)BackupSettings::value('backup_enable'),
                'time' => BackupSettings::scheduleTime(),
                'driver' => BackupSettings::value('backup_driver'),
                'mysqldump_found' => DatabaseDumper::findMysqldump() !== null,
                'local_dir' => $dir,
                'local_keep' => (int)BackupSettings::value('backup_local_keep'),
                's3_enabled' => (int)BackupSettings::value('backup_s3_enable'),
                's3_bucket' => BackupSettings::value('backup_s3_bucket'),
                's3_prefix' => BackupService::remotePrefix(),
                's3_keep' => (int)BackupSettings::value('backup_s3_keep'),
                'last_run' => Cache::get(BackupService::LAST_RUN_CACHE_KEY),
                'local_backups' => is_dir($dir) ? array_slice(BackupService::localBackups($dir), 0, 100) : [],
            ],
        ]);
    }
}
