<?php

namespace App\Ext\Settings;

/** Settings of the database backup command (php artisan v2board:backup). */
class BackupSettings
{
    const DEFAULTS = [
        'backup_enable' => 0,
        'backup_time' => '4:30',
        'backup_driver' => 'auto',
        'backup_local_dir' => null, // storage/backups
        'backup_local_keep' => 7,
        'backup_s3_enable' => 0,
        'backup_s3_endpoint' => null,
        'backup_s3_region' => 'auto',
        'backup_s3_bucket' => null,
        'backup_s3_access_key' => null,
        'backup_s3_secret_key' => null,
        'backup_s3_prefix' => 'v2board-backups/',
        'backup_s3_path_style' => 1,
        'backup_s3_keep' => 0,
    ];

    public static function definitions(): array
    {
        return [
            'group' => 'backup',
            'title' => '数据库备份',
            'order' => 95,
            'fields' => [
                'backup_enable' => [
                    'label' => '启用每日自动备份',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['backup_enable'],
                    'help' => '开启后每天在下方时间执行 php artisan v2board:backup（需要已配置 Laravel 计划任务 schedule:run）。关闭时也可手动执行该命令。',
                ],
                'backup_time' => [
                    'label' => '每日备份时间',
                    'type' => 'text',
                    'default' => self::DEFAULTS['backup_time'],
                    'rules' => ['regex:/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/'],
                    'placeholder' => '4:30',
                    'help' => '24 小时制 HH:MM，服务器时区',
                ],
                'backup_driver' => [
                    'label' => '导出方式',
                    'type' => 'select',
                    'options' => ['auto' => '自动（优先 mysqldump）', 'mysqldump' => 'mysqldump', 'php' => 'PHP 逐表导出'],
                    'default' => self::DEFAULTS['backup_driver'],
                    'rules' => 'in:auto,mysqldump,php',
                    'help' => '找不到 mysqldump 时自动改用 PHP 逐表导出（较慢，但不依赖外部程序）',
                ],
                'backup_local_dir' => [
                    'label' => '本地备份目录',
                    'type' => 'text',
                    'rules' => ['string', 'max:255', 'regex:/^\//'],
                    'placeholder' => '/www/v2board/storage/backups',
                    'help' => '绝对路径，留空为 storage/backups。不能放在 public 目录下（备份包含用户数据）',
                ],
                'backup_local_keep' => [
                    'label' => '本地保留份数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['backup_local_keep'],
                    'rules' => 'integer|min:0|max:1000',
                    'help' => '只保留最新的 N 份本地备份，0 表示不清理',
                ],
                'backup_s3_enable' => [
                    'label' => '上传到 S3 / R2',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['backup_s3_enable'],
                    'help' => '支持 AWS S3、Cloudflare R2、MinIO 等 S3 兼容存储',
                ],
                'backup_s3_endpoint' => [
                    'label' => 'S3 Endpoint',
                    'type' => 'text',
                    'rules' => ['url', 'max:255', 'regex:/^https?:\/\/[^\/]+\/?$/i'],
                    'placeholder' => 'https://<account_id>.r2.cloudflarestorage.com',
                    'help' => '只填协议和域名。AWS 例：https://s3.ap-east-1.amazonaws.com；R2 例：https://<account_id>.r2.cloudflarestorage.com',
                ],
                'backup_s3_region' => [
                    'label' => 'Region',
                    'type' => 'text',
                    'default' => self::DEFAULTS['backup_s3_region'],
                    'rules' => ['regex:/^[a-z0-9\-]{1,32}$/'],
                    'help' => 'R2 填 auto；AWS 填存储桶所在区域，如 us-east-1',
                ],
                'backup_s3_bucket' => [
                    'label' => 'Bucket',
                    'type' => 'text',
                    'rules' => ['regex:/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/'],
                ],
                'backup_s3_access_key' => [
                    'label' => 'Access Key ID',
                    'type' => 'text',
                    'rules' => 'string|max:255',
                ],
                'backup_s3_secret_key' => [
                    'label' => 'Secret Access Key',
                    'type' => 'password',
                    'rules' => 'string|max:255',
                ],
                'backup_s3_prefix' => [
                    'label' => '对象前缀',
                    'type' => 'text',
                    'default' => self::DEFAULTS['backup_s3_prefix'],
                    'rules' => ['string', 'max:200', 'regex:/^[A-Za-z0-9!_.*\'()\/\-]*$/'],
                    'help' => '备份对象名为 前缀 + v2board-backup-日期-时间.sql.gz',
                ],
                'backup_s3_path_style' => [
                    'label' => 'Path-style 地址',
                    'type' => 'switch',
                    'default' => self::DEFAULTS['backup_s3_path_style'],
                    'help' => '开启：https://endpoint/bucket/key（R2、MinIO）；关闭：https://bucket.endpoint/key（AWS 虚拟主机风格）',
                ],
                'backup_s3_keep' => [
                    'label' => '远端保留份数',
                    'type' => 'number',
                    'default' => self::DEFAULTS['backup_s3_keep'],
                    'rules' => 'integer|min:0|max:10000',
                    'help' => '上传后只保留前缀下最新的 N 份备份（只清理本程序生成的备份文件），0 表示不清理。需要 List 和 Delete 权限',
                ],
            ],
        ];
    }

    /** Current value; empty/null falls back to the default (ExtSettings stores '' as null). */
    public static function value(string $key)
    {
        $value = config('v2board.' . $key);
        if ($value === null || $value === '') {
            return self::DEFAULTS[$key] ?? null;
        }
        return $value;
    }

    public static function localDir(): string
    {
        return rtrim((string)(self::value('backup_local_dir') ?: storage_path('backups')), '/');
    }

    public static function scheduleTime(): string
    {
        $time = (string)self::value('backup_time');
        return preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $time) ? $time : self::DEFAULTS['backup_time'];
    }
}
