<?php

namespace App\Console\Commands;

use App\Ext\Backup\BackupService;
use Illuminate\Console\Command;

class V2boardBackup extends Command
{
    protected $signature = 'v2board:backup
        {--no-upload : Keep the dump local, skip S3 even if enabled}
        {--driver= : auto, mysqldump or php (default: the backup_driver setting)}';

    protected $description = '备份数据库（gzip，可上传到 S3 / R2）';

    public function handle()
    {
        $driver = $this->option('driver');
        if ($driver !== null && !in_array($driver, ['auto', 'mysqldump', 'php'], true)) {
            $this->error('--driver must be auto, mysqldump or php');
            return 1;
        }
        ini_set('memory_limit', '512M');
        $service = new BackupService(function ($message) {
            $this->line($message);
        });
        $options = ['no_upload' => (bool)$this->option('no-upload')];
        if ($driver !== null) $options['driver'] = $driver;
        try {
            $result = $service->run($options);
        } catch (\Throwable $e) {
            $this->error('backup failed: ' . $e->getMessage());
            report($e);
            return 1;
        }
        $this->info('backup ok: ' . basename($result['file']) . ($result['uploaded'] ? ' (uploaded)' : ''));
        return 0;
    }
}
