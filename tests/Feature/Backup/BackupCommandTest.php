<?php

namespace Tests\Feature\Backup;

use App\Ext\Backup\BackupService;
use App\Ext\Backup\DatabaseDumper;
use App\Ext\Backup\SigV4;
use App\Utils\ExtSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

class BackupCommandTest extends DatabaseTestCase
{
    private $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/v2b-backup-test-' . uniqid();
        config([
            'v2board.backup_local_dir' => $this->dir,
            'v2board.backup_local_keep' => 7,
            'v2board.backup_driver' => 'php',
            'v2board.backup_s3_enable' => 0,
            'v2board.backup_s3_endpoint' => 'https://acct123.r2.cloudflarestorage.com',
            'v2board.backup_s3_region' => 'auto',
            'v2board.backup_s3_bucket' => 'my-backups',
            'v2board.backup_s3_access_key' => 'AKIDTEST',
            'v2board.backup_s3_secret_key' => 'test-secret-key',
            'v2board.backup_s3_prefix' => 'v2board-backups/',
            'v2board.backup_s3_path_style' => 1,
            'v2board.backup_s3_keep' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) @unlink($file);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** Case-insensitive header read (Laravel's Request::header() is case-sensitive). */
    private static function hdr(Request $request, string $name): string
    {
        return $request->toPsrRequest()->getHeaderLine($name);
    }

    private function onlyBackup(): string
    {
        $files = glob($this->dir . '/v2board-backup-*.sql.gz');
        $this->assertCount(1, $files);
        return $files[0];
    }

    private function enableS3(array $extra = []): void
    {
        config(array_merge(['v2board.backup_s3_enable' => 1], $extra));
    }

    private function listXml(array $keys, bool $truncated = false, string $next = ''): string
    {
        $items = '';
        foreach ($keys as $key) {
            $items .= "<Contents><Key>{$key}</Key><LastModified>2026-12-01T00:00:00.000Z</LastModified><Size>10</Size></Contents>";
        }
        return '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Name>my-backups</Name><IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>'
            . ($next !== '' ? "<NextContinuationToken>{$next}</NextContinuationToken>" : '') . $items . '</ListBucketResult>';
    }

    public function testPhpDumperWritesRestorableGzip()
    {
        $user = $this->createUser(['email' => "o'brien+backup@example.com", 'remarks' => "multi\nline \\ \"quoted\" 中文"]);

        $this->artisan('v2board:backup')->assertExitCode(0);

        $file = $this->onlyBackup();
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $sql = gzdecode(file_get_contents($file));
        $this->assertNotFalse($sql);
        $this->assertStringContainsString('CREATE TABLE `v2_user`', $sql);
        $this->assertStringContainsString('CREATE TABLE `v2_order`', $sql);

        // restore into a scratch database and read the row back
        $config = config('database.connections.mysql');
        $scratch = $config['database'] . '_restore';
        $pdo = new \PDO("mysql:host={$config['host']};port={$config['port']};charset=utf8mb4", $config['username'], $config['password']);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
        $pdo->exec("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4");
        try {
            $pdo->exec("USE `{$scratch}`");
            $pdo->exec($sql);
            $check = new \PDO("mysql:host={$config['host']};port={$config['port']};dbname={$scratch};charset=utf8mb4", $config['username'], $config['password']);
            $this->assertGreaterThan(20, (int)$check->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$scratch}'")->fetchColumn());
            $row = $check->query("SELECT email, remarks, uuid FROM v2_user WHERE id = " . (int)$user->id)->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame($user->email, $row['email']);
            $this->assertSame($user->remarks, $row['remarks']);
            $this->assertSame($user->uuid, $row['uuid']);
        } finally {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
        }
    }

    public function testMysqldumpDriver()
    {
        if (!DatabaseDumper::findMysqldump()) {
            $this->markTestSkipped('mysqldump not installed');
        }
        $this->artisan('v2board:backup', ['--driver' => 'mysqldump'])->assertExitCode(0);
        $sql = gzdecode(file_get_contents($this->onlyBackup()));
        $this->assertStringContainsString('CREATE TABLE `v2_user`', $sql);
        $this->assertSame('mysqldump', Cache::get(BackupService::LAST_RUN_CACHE_KEY)['driver']);
    }

    public function testMysqldumpFailureIsReported()
    {
        if (!DatabaseDumper::findMysqldump()) {
            $this->markTestSkipped('mysqldump not installed');
        }
        config(['database.connections.mysql.password' => 'wrong-password']);
        $this->artisan('v2board:backup', ['--driver' => 'mysqldump'])->assertExitCode(1);
        $this->assertSame([], glob($this->dir . '/*.sql.gz'));
        $last = Cache::get(BackupService::LAST_RUN_CACHE_KEY);
        $this->assertFalse($last['ok']);
        $this->assertStringContainsString('mysqldump failed', $last['error']);
        $this->assertStringNotContainsString('wrong-password', $last['error']);
    }

    public function testUploadsWithValidSigV4PathStyle()
    {
        $this->enableS3();
        Http::fake(['*' => Http::response('', 200)]);

        $this->artisan('v2board:backup')->assertExitCode(0);
        $file = $this->onlyBackup();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($file) {
            $this->assertSame('PUT', $request->method());
            $this->assertSame('https://acct123.r2.cloudflarestorage.com/my-backups/v2board-backups/' . basename($file), $request->url());
            $this->assertSame(file_get_contents($file), $request->body());
            $this->assertSame(hash_file('sha256', $file), self::hdr($request, 'x-amz-content-sha256'));
            $this->assertSame('application/gzip', self::hdr($request, 'Content-Type'));

            // recompute the signature from what was actually sent
            $auth = self::hdr($request, 'Authorization');
            $this->assertMatchesRegularExpression('#^AWS4-HMAC-SHA256 Credential=AKIDTEST/\d{8}/auto/s3/aws4_request, SignedHeaders=([a-z0-9;\-]+), Signature=[0-9a-f]{64}$#', $auth);
            preg_match('/SignedHeaders=([a-z0-9;\-]+)/', $auth, $m);
            $signed = explode(';', $m[1]);
            $this->assertSame(['content-length', 'content-type', 'host', 'x-amz-content-sha256', 'x-amz-date'], $signed);
            $sent = [];
            foreach ($signed as $name) {
                $this->assertTrue($request->toPsrRequest()->hasHeader($name), "signed header {$name} not sent");
                $sent[$name] = self::hdr($request, $name);
            }
            $this->assertSame('acct123.r2.cloudflarestorage.com', $sent['host']);
            $this->assertSame((string)filesize($file), $sent['content-length']);
            $time = \DateTime::createFromFormat('Ymd\THis\Z', $sent['x-amz-date'], new \DateTimeZone('UTC'))->getTimestamp();
            $expected = (new SigV4('AKIDTEST', 'test-secret-key', 'auto'))
                ->sign('PUT', $request->url(), $sent, $sent['x-amz-content-sha256'], $time);
            $this->assertSame($expected['authorization'], $auth);
            $this->assertStringNotContainsString('test-secret-key', json_encode($request->headers()));
            return true;
        });
        $last = Cache::get(BackupService::LAST_RUN_CACHE_KEY);
        $this->assertTrue($last['ok']);
        $this->assertTrue($last['uploaded']);
        $this->assertSame('v2board-backups/' . basename($file), $last['remote_key']);
    }

    public function testVirtualHostedStyleUrl()
    {
        $this->enableS3([
            'v2board.backup_s3_endpoint' => 'https://s3.us-east-1.amazonaws.com/',
            'v2board.backup_s3_region' => 'us-east-1',
            'v2board.backup_s3_path_style' => 0,
            'v2board.backup_s3_prefix' => 'db',
        ]);
        Http::fake(['*' => Http::response('', 200)]);
        $this->artisan('v2board:backup')->assertExitCode(0);
        $file = $this->onlyBackup();
        Http::assertSent(function (Request $request) use ($file) {
            return $request->url() === 'https://my-backups.s3.us-east-1.amazonaws.com/db/' . basename($file)
                && strpos(self::hdr($request, 'Authorization'), '/us-east-1/s3/aws4_request') !== false;
        });
    }

    public function testRemoteRetentionDeletesOnlyOldOwnBackups()
    {
        $this->enableS3(['v2board.backup_s3_keep' => 2]);
        $p = 'v2board-backups/';
        Http::fake(function (Request $request) use ($p) {
            if ($request->method() === 'GET') {
                if (strpos($request->url(), 'continuation-token=') === false) {
                    return Http::response($this->listXml([
                        "{$p}v2board-backup-20261101-043000.sql.gz",
                        "{$p}notes.txt",
                        "{$p}nested/v2board-backup-20200101-000000.sql.gz",
                    ], true, 'page/2+token'), 200);
                }
                return Http::response($this->listXml([
                    "{$p}v2board-backup-20261201-043000.sql.gz",
                    "{$p}v2board-backup-20261130-043000.sql.gz",
                    "{$p}v2board-backup-20261201-043000-1.sql.gz",
                ]), 200);
            }
            return Http::response('', $request->method() === 'DELETE' ? 204 : 200);
        });

        $this->artisan('v2board:backup')->assertExitCode(0);

        $gets = Http::recorded(function (Request $request) {
            return $request->method() === 'GET';
        });
        $gets = $gets->values();
        $this->assertCount(2, $gets);
        $this->assertSame(
            'https://acct123.r2.cloudflarestorage.com/my-backups?list-type=2&prefix=v2board-backups%2F',
            $gets[0][0]->url()
        );
        $this->assertStringContainsString('continuation-token=page%2F2%2Btoken', $gets[1][0]->url());

        $deleted = Http::recorded(function (Request $request) {
            return $request->method() === 'DELETE';
        })->map(function ($pair) {
            return $pair[0]->url();
        })->all();
        sort($deleted);
        $base = 'https://acct123.r2.cloudflarestorage.com/my-backups/v2board-backups/';
        $this->assertSame([
            $base . 'v2board-backup-20261101-043000.sql.gz',
            $base . 'v2board-backup-20261130-043000.sql.gz',
        ], $deleted);
    }

    public function testUploadFailureKeepsLocalFileAndFails()
    {
        $this->enableS3();
        Event::fake(['ext.backup.completed', 'ext.backup.failed']);
        Http::fake(['*' => Http::response('<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>', 403)]);

        $this->artisan('v2board:backup')->assertExitCode(1);

        $this->onlyBackup(); // dump kept locally
        $last = Cache::get(BackupService::LAST_RUN_CACHE_KEY);
        $this->assertFalse($last['ok']);
        $this->assertStringContainsString('HTTP 403 (AccessDenied: Access Denied)', $last['error']);
        Event::assertDispatched('ext.backup.failed', function ($name, $payload) {
            return strpos($payload[0]['error'], 'AccessDenied') !== false;
        });
        Event::assertNotDispatched('ext.backup.completed');
    }

    public function testCompletedEventCarriesNoSecrets()
    {
        $this->enableS3();
        Http::fake(['*' => Http::response('', 200)]);
        Event::fake(['ext.backup.completed', 'ext.backup.failed']);
        $this->artisan('v2board:backup')->assertExitCode(0);
        Event::assertDispatched('ext.backup.completed', function ($name, $payload) {
            $data = $payload[0];
            $this->assertSame(['file', 'size', 'driver', 'uploaded', 'remote_key', 'started_at'], array_keys($data));
            $this->assertTrue($data['uploaded']);
            $this->assertStringNotContainsString($this->dir, json_encode($data));
            $this->assertStringNotContainsString('test-secret-key', json_encode($data));
            return true;
        });
    }

    public function testNoUploadOptionAndDisabledS3SendNothing()
    {
        Http::fake();
        $this->artisan('v2board:backup')->assertExitCode(0);
        $this->enableS3();
        $this->artisan('v2board:backup', ['--no-upload' => true])->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function testLocalRetentionKeepsNewestOnly()
    {
        mkdir($this->dir, 0700, true);
        foreach (['20251201-043000', '20251202-043000', '20251203-043000', '20251204-043000', '20251204-043000-1'] as $stamp) {
            file_put_contents("{$this->dir}/v2board-backup-{$stamp}.sql.gz", 'old');
        }
        file_put_contents("{$this->dir}/unrelated.sql.gz", 'keep me');
        config(['v2board.backup_local_keep' => 3]);

        $this->artisan('v2board:backup')->assertExitCode(0);

        $names = array_map('basename', glob($this->dir . '/*'));
        sort($names);
        $this->assertCount(4, $names);
        $this->assertContains('unrelated.sql.gz', $names);
        $this->assertContains('v2board-backup-20251204-043000.sql.gz', $names);
        $this->assertContains('v2board-backup-20251204-043000-1.sql.gz', $names);
        $this->assertNotContains('v2board-backup-20251203-043000.sql.gz', $names);
        $this->assertSame(date('Ymd'), substr(BackupService::localBackups($this->dir)[0]['name'], 15, 8)); // the new one is newest
    }

    public function testZeroLocalKeepMeansKeepAll()
    {
        mkdir($this->dir, 0700, true);
        foreach (range(1, 4) as $i) {
            file_put_contents("{$this->dir}/v2board-backup-2025120{$i}-043000.sql.gz", 'old');
        }
        config(['v2board.backup_local_keep' => 0]);
        $this->artisan('v2board:backup')->assertExitCode(0);
        $this->assertCount(5, glob($this->dir . '/*.sql.gz'));
    }

    public function testRefusesPublicDirectoryAndBadDriver()
    {
        config(['v2board.backup_local_dir' => public_path('backups')]);
        $this->artisan('v2board:backup')->assertExitCode(1);
        $this->assertDirectoryDoesNotExist(public_path('backups'));
        $this->assertStringContainsString('public', Cache::get(BackupService::LAST_RUN_CACHE_KEY)['error']);

        $this->artisan('v2board:backup', ['--driver' => 'rm -rf'])->assertExitCode(1);
    }

    public function testNameOrderingIsChronological()
    {
        $names = [
            'v2board-backup-20261219-120000.sql.gz',
            'v2board-backup-20261219-043000-1.sql.gz',
            'v2board-backup-20261219-043000.sql.gz',
            'v2board-backup-20251231-235959.sql.gz',
            'v2board-backup-20261219-043000-10.sql.gz',
            'v2board-backup-20261219-043000-2.sql.gz',
        ];
        usort($names, [BackupService::class, 'compareNames']);
        $this->assertSame([
            'v2board-backup-20251231-235959.sql.gz',
            'v2board-backup-20261219-043000.sql.gz',
            'v2board-backup-20261219-043000-1.sql.gz',
            'v2board-backup-20261219-043000-2.sql.gz',
            'v2board-backup-20261219-043000-10.sql.gz',
            'v2board-backup-20261219-120000.sql.gz',
        ], $names);
    }

    public function testScheduledOnlyWhenEnabled()
    {
        $events = function () {
            $schedule = new Schedule();
            $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
            $method = new \ReflectionMethod($kernel, 'schedule');
            $method->setAccessible(true);
            $method->invoke($kernel, $schedule);
            return array_values(array_filter($schedule->events(), function ($event) {
                return strpos($event->command, 'v2board:backup') !== false;
            }));
        };
        config(['v2board.backup_enable' => 0]);
        $this->assertCount(0, $events());

        config(['v2board.backup_enable' => 1, 'v2board.backup_time' => '5:45']);
        $found = $events();
        $this->assertCount(1, $found);
        $this->assertSame('45 5 * * *', $found[0]->expression);

        config(['v2board.backup_time' => 'bogus']);
        $this->assertSame('30 4 * * *', $events()[0]->expression);
    }

    public function testSecretIsMaskedInSettings()
    {
        $fields = collect(ExtSettings::fetch())->firstWhere('group', 'backup')['fields'];
        $this->assertSame('password', $fields['backup_s3_secret_key']['type']);
        $this->assertSame('', $fields['backup_s3_secret_key']['value']);
        $this->assertTrue($fields['backup_s3_secret_key']['has_value']);
        $this->assertSame(0, $fields['backup_enable']['default']); // off by default

        $admin = $this->createAdmin();
        $response = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/settings/fetch', $this->asUser($admin));
        $response->assertOk();
        $this->assertStringNotContainsString('test-secret-key', $response->getContent());
    }

    public function testAdminStatusEndpoint()
    {
        $this->artisan('v2board:backup')->assertExitCode(0);
        $admin = $this->createAdmin();
        $url = '/api/v1/' . $this->adminPath() . '/ext/backup/status';

        $response = $this->getJson($url, $this->asUser($admin));
        $response->assertOk();
        $response->assertJsonPath('data.enabled', 0);
        $response->assertJsonPath('data.last_run.ok', true);
        $response->assertJsonPath('data.s3_bucket', 'my-backups');
        $this->assertCount(1, $response->json('data.local_backups'));
        $this->assertStringNotContainsString('test-secret-key', $response->getContent());
        $this->assertStringNotContainsString('AKIDTEST', $response->getContent());

        $this->getJson($url, $this->asUser($this->createUser()))->assertStatus(403);
        $this->getJson($url)->assertStatus(403);
    }

    public function testSettingsValidation()
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        ExtSettings::save(['backup_s3_endpoint' => 'https://example.com/path/not/allowed']);
    }
}
