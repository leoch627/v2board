<?php

namespace App\Ext\Backup;

use App\Ext\Settings\BackupSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/**
 * Runs one backup: dump -> gzip -> optional S3 upload -> local and remote
 * retention. Used by `php artisan v2board:backup`.
 */
class BackupService
{
    const NAME_PATTERN = '/^v2board-backup-\d{8}-\d{6}(-\d+)?\.sql\.gz$/';
    const LAST_RUN_CACHE_KEY = 'ext_backup_last_run';

    /** @var callable|null */
    private $logger;

    public function __construct(?callable $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * @return array result summary (no secrets)
     * @throws \Throwable
     */
    public function run(array $options = []): array
    {
        $started = time();
        $result = ['started_at' => $started, 'file' => null, 'size' => 0, 'driver' => null, 'uploaded' => false,
            'remote_key' => null, 'local_deleted' => [], 'remote_deleted' => []];
        try {
            $dir = BackupSettings::localDir();
            $this->ensureDirectory($dir);
            $path = $this->newFilePath($dir, $started);

            $driver = $options['driver'] ?? BackupSettings::value('backup_driver');
            $this->log("dumping database ({$driver})");
            $result['driver'] = (new DatabaseDumper())->dump($path, $driver);
            @chmod($path, 0600);
            clearstatcache(true, $path);
            $result['file'] = $path;
            $result['size'] = filesize($path);
            $this->log('wrote ' . $path . ' (' . $result['size'] . ' bytes)');

            $upload = !($options['no_upload'] ?? false) && (int)BackupSettings::value('backup_s3_enable');
            if ($upload) {
                $client = $options['client'] ?? S3Client::fromConfig();
                $key = self::remotePrefix() . basename($path);
                $this->log("uploading to {$key}");
                $client->putFile($key, $path, 'application/gzip');
                $result['uploaded'] = true;
                $result['remote_key'] = $key;
                $keepRemote = (int)BackupSettings::value('backup_s3_keep');
                if ($keepRemote > 0) {
                    $result['remote_deleted'] = $this->pruneRemote($client, $keepRemote);
                }
            }

            $keepLocal = (int)BackupSettings::value('backup_local_keep');
            if ($keepLocal > 0) {
                $result['local_deleted'] = $this->pruneLocal($dir, $keepLocal);
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            $this->remember($result, false);
            Event::dispatch('ext.backup.failed', [[
                'error' => mb_substr($e->getMessage(), 0, 500),
                'started_at' => $started,
            ]]);
            throw $e;
        }
        $this->remember($result, true);
        Event::dispatch('ext.backup.completed', [[
            'file' => basename($result['file']),
            'size' => $result['size'],
            'driver' => $result['driver'],
            'uploaded' => $result['uploaded'],
            'remote_key' => $result['remote_key'],
            'started_at' => $started,
        ]]);
        return $result;
    }

    public static function remotePrefix(): string
    {
        $prefix = ltrim((string)BackupSettings::value('backup_s3_prefix'), '/');
        if ($prefix !== '' && substr($prefix, -1) !== '/') $prefix .= '/';
        return $prefix;
    }

    /** Local backups, newest first. */
    public static function localBackups(?string $dir = null): array
    {
        $dir = $dir ?? BackupSettings::localDir();
        $files = [];
        foreach (glob($dir . '/v2board-backup-*.sql.gz') ?: [] as $file) {
            if (!preg_match(self::NAME_PATTERN, basename($file))) continue;
            $files[] = ['name' => basename($file), 'size' => filesize($file), 'created_at' => filemtime($file)];
        }
        usort($files, function ($a, $b) {
            return self::compareNames($b['name'], $a['name']);
        });
        return $files;
    }

    /** Chronological order of backup names (a same-second "-N" suffix sorts after the plain name). */
    public static function compareNames(string $a, string $b): int
    {
        return strnatcmp(preg_replace('/\.sql\.gz$/', '', $a), preg_replace('/\.sql\.gz$/', '', $b));
    }

    private function pruneLocal(string $dir, int $keep): array
    {
        $deleted = [];
        foreach (array_slice(self::localBackups($dir), $keep) as $file) {
            if (@unlink($dir . '/' . $file['name'])) {
                $deleted[] = $file['name'];
                $this->log('deleted local ' . $file['name']);
            }
        }
        return $deleted;
    }

    private function pruneRemote(S3Client $client, int $keep): array
    {
        $prefix = self::remotePrefix();
        $ours = array_values(array_filter($client->listObjects($prefix), function ($object) use ($prefix) {
            $rest = substr($object['key'], strlen($prefix));
            return strpos($rest, '/') === false && preg_match(self::NAME_PATTERN, $rest);
        }));
        // names carry the timestamp, so lexical order is chronological
        usort($ours, function ($a, $b) {
            return self::compareNames($b['key'], $a['key']);
        });
        $deleted = [];
        foreach (array_slice($ours, $keep) as $object) {
            $client->delete($object['key']);
            $deleted[] = $object['key'];
            $this->log('deleted remote ' . $object['key']);
        }
        return $deleted;
    }

    private function ensureDirectory(string $dir): void
    {
        $real = realpath($dir) ?: $dir;
        $public = realpath(public_path()) ?: public_path();
        if ($real === $public || strpos(rtrim($real, '/') . '/', rtrim($public, '/') . '/') === 0) {
            throw new \RuntimeException('backup directory must not be inside the public web root');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create backup directory {$dir}");
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException("backup directory {$dir} is not writable");
        }
    }

    private function newFilePath(string $dir, int $time): string
    {
        $base = 'v2board-backup-' . date('Ymd-His', $time);
        $path = "{$dir}/{$base}.sql.gz";
        for ($i = 1; file_exists($path); $i++) {
            $path = "{$dir}/{$base}-{$i}.sql.gz";
        }
        return $path;
    }

    private function remember(array $result, bool $ok): void
    {
        Cache::forever(self::LAST_RUN_CACHE_KEY, [
            'ok' => $ok,
            'started_at' => $result['started_at'],
            'finished_at' => time(),
            'file' => $result['file'] ? basename($result['file']) : null,
            'size' => $result['size'],
            'driver' => $result['driver'],
            'uploaded' => $result['uploaded'],
            'remote_key' => $result['remote_key'],
            'error' => isset($result['error']) ? mb_substr($result['error'], 0, 500) : null,
        ]);
    }

    private function log(string $message): void
    {
        if ($this->logger) ($this->logger)($message);
    }
}
