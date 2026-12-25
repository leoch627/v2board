<?php

namespace Tests\Feature\V2node;

use App\Ext\V2node\PackageStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class V2nodePackageTest extends TestCase
{
    const BASE = '/api/v1/guest/v2node';
    const ZIP = 'v2node-linux-64.zip';

    private $storage;
    private $tag = 'v1.0.0';
    private $digest;
    private $down = false;
    private $zip = "zip\0bytes";

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/v2node-pkg-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->storage);
        $this->app->useStoragePath($this->storage);
        $this->digest = hash('sha256', "zip\0bytes");
        Http::fake(function ($request) {
            if ($this->down) return Http::response('', 502);
            $url = $request->url();
            if (strpos($url, 'api.github.com')) {
                return Http::response(['tag_name' => $this->tag, 'assets' => [
                    ['name' => self::ZIP, 'digest' => 'sha256:' . $this->digest],
                    ['name' => 'evil.zip', 'digest' => 'sha256:' . $this->digest],
                    ['name' => 'SHA256SUMS', 'digest' => null],
                ]]);
            }
            if (strpos($url, 'deploy.sh')) return Http::response("#!/usr/bin/env bash\necho hi\n");
            return Http::response($this->zip);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function expire(): void
    {
        foreach (glob(PackageStore::dir() . '/*.next') as $f) touch($f, time() - 1);
    }

    public function testServesScriptLatestAndPackageFromCache()
    {
        $this->assertSame("#!/usr/bin/env bash\necho hi\n", $this->get(self::BASE . '/deploy.sh')->assertOk()->getContent());
        $this->assertSame("v1.0.0\n", $this->get(self::BASE . '/latest')->assertOk()->getContent());
        $this->assertSame("zip\0bytes", $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertOk()->getContent());
        Http::assertSentCount(3);
        $this->get(self::BASE . '/deploy.sh')->assertOk();
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertOk();
        Http::assertSentCount(3);
        // GitHub 断了：过期后继续用上一份，而且不会每次请求都去连
        $this->down = true;
        $this->expire();
        $this->get(self::BASE . '/deploy.sh')->assertOk();
        $this->get(self::BASE . '/latest')->assertOk();
        $this->get(self::BASE . '/latest')->assertOk();
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertOk();
        Http::assertSentCount(5);
    }

    public function testRejectsUnknownFilesAndTags()
    {
        foreach (['v0.9.0/' . self::ZIP, 'v1.0.0/evil.zip', '..%2F..%2F.env/' . self::ZIP, 'v1..0/' . self::ZIP, 'v1.0.0/SHA256SUMS'] as $path) {
            $this->get(self::BASE . '/' . $path)->assertStatus(404);
        }
        Http::assertNotSent(function ($r) { return strpos($r->url(), '/releases/download/') !== false; });
    }

    public function testTamperedPackageIsNotStored()
    {
        $this->digest = str_repeat('a', 64);
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertStatus(404);
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertStatus(404);
        $this->assertFileDoesNotExist(PackageStore::dir() . '/pkg/v1.0.0/' . self::ZIP);
        Http::assertSentCount(2); // 1 分钟内不重复下载
    }

    public function testRepublishedPackageIsFetchedAgain()
    {
        $url = self::BASE . '/v1.0.0/' . self::ZIP;
        $this->get($url)->assertOk();
        $this->zip = "new\0bytes";
        $this->digest = hash('sha256', $this->zip);
        $this->expire();
        $this->assertSame($this->zip, $this->get($url)->assertOk()->getContent());
        $this->get($url)->assertOk();
        Http::assertSentCount(4);
    }

    public function testBusyAndRateLimit()
    {
        $this->get(self::BASE . '/latest')->assertOk();
        $fp = fopen(PackageStore::dir() . '/' . self::ZIP . '.lock', 'c');
        flock($fp, LOCK_EX);
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertStatus(503)->assertHeader('Retry-After', 5);
        fclose($fp);
        for ($i = 0; $i < 19; $i++) $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertOk();
        $this->get(self::BASE . '/v1.0.0/' . self::ZIP)->assertStatus(429);
    }

    public function testTotalDownloadsAreCapped()
    {
        $url = self::BASE . '/v1.0.0/' . self::ZIP;
        foreach (['192.0.2.1', '192.0.2.2'] as $ip) {
            for ($i = 0; $i < 15; $i++) $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($url)->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3'])->get($url)->assertStatus(503);
        $this->get(self::BASE . '/deploy.sh')->assertOk();
    }

    public function testKeepsTwoTags()
    {
        foreach (['v1.0.0', 'v1.0.1', 'v1.0.2'] as $i => $tag) {
            $this->tag = $tag;
            $this->expire();
            $this->get(self::BASE . '/' . $tag . '/' . self::ZIP)->assertOk();
            touch(PackageStore::dir() . '/pkg/' . $tag, time() - 100 + $i);
        }
        $this->assertSame(['v1.0.1', 'v1.0.2'], array_map('basename', File::directories(PackageStore::dir() . '/pkg')));
        $this->get(self::BASE . '/v1.0.1/' . self::ZIP)->assertOk();
    }
}
