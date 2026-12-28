<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\Server\UniProxyController;
use App\Services\OnlineLimitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OnlineLimitTest extends TestCase
{
    private $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'online_limit' => ['mode' => 'record', 'plans' => [4 => 3], 'after' => 600, 'shared_users' => 5, 'ignore' => []],
        ]);
        DB::purge('sqlite');
        Schema::create('v2_user', function ($t) {
            $t->integer('id');
            $t->integer('plan_id')->nullable();
            foreach (['u', 'd', 'banned'] as $c) $t->integer($c)->default(0);
            $t->integer('transfer_enable')->default(1);
            $t->integer('expired_at')->nullable();
            $t->integer('device_limit')->nullable();
        });
    }

    private function service()
    {
        return new class($this->log) extends OnlineLimitService {
            private $log;

            public function __construct(&$log)
            {
                $this->log = &$log;
            }

            protected function write(array $row)
            {
                $this->log[] = $row;
            }
        };
    }

    private function online(int $uid, array $ips, int $now)
    {
        Cache::put('ALIVE_IP_USER_' . $uid, ['vless1' => ['aliveips' => $ips, 'lastupdateAt' => $now], 'alive_ip' => count($ips)], 7200);
    }

    private function controller()
    {
        $c = (new \ReflectionClass(UniProxyController::class))->newInstanceWithoutConstructor();
        foreach (['nodeType' => 'vless', 'nodeId' => 7] as $k => $v) {
            $p = new \ReflectionProperty($c, $k);
            $p->setAccessible(true);
            $p->setValue($c, $v);
        }
        return $c;
    }

    private function runMinutes(int $n, array $online, int $start)
    {
        for ($i = 0; $i < $n; $i++) {
            foreach ($online as $uid => $ips) $this->online($uid, $ips, $start + $i * 60);
            $this->service()->run($start + $i * 60);
        }
    }

    public function testRecordOnlyLogs()
    {
        DB::table('v2_user')->insert([['id' => 1, 'plan_id' => 4], ['id' => 2, 'plan_id' => 5], ['id' => 3, 'plan_id' => 4]]);
        $four = ['1.1.1.1', '2.2.2.2', '3.3.3.3', '4.4.4.4'];
        $dual = ['1.1.1.1', '2.2.2.2', '3.3.3.3', '2400:1::1', '2400:2::1', '2400:3::1'];
        $t = time();
        $this->runMinutes(12, [1 => $four, 2 => $four, 3 => $dual], $t);
        $this->assertCount(1, $this->log);
        $this->assertSame(['event' => 'start', 'nets' => 4, 'nodes' => 1, 'mode' => 'record', 'uid' => 1, 'plan_id' => 4, 'limit' => 3, 'family' => 4],
            array_diff_key($this->log[0], ['time' => 0]));
        $this->assertNull(Cache::get(OnlineLimitService::ALLOW_KEY));
        $this->assertStringNotContainsString('1.1.1', json_encode($this->log));
        $this->assertSame('{"alive":{}}', $this->controller()->alivelist(new Request())->getContent());

        $this->service()->run($t + 3000); // 全部离线
        $this->assertSame('end', $this->log[1]['event']);
        $this->assertSame([2400, 660, 4], [$this->log[1]['duration'], $this->log[1]['over'], $this->log[1]['peak']]);
        $this->assertNull(Cache::get('ONLINE_LIMIT_USER_1'));
        $this->assertSame(0, DB::table('v2_user')->whereNotNull('device_limit')->count());
    }

    public function testEnforceSendsSeats()
    {
        config(['online_limit.mode' => 'enforce']);
        DB::table('v2_user')->insert([['id' => 1, 'plan_id' => 4]]);
        $this->assertSame('{"alive":{},"net_limit":true,"allow":{}}', $this->controller()->alivelist(new Request())->getContent());
        $this->runMinutes(11, [1 => ['1.1.1.1', '2.2.2.2', '3.3.3.3', '4.4.4.4', '2400:1::1']], time());
        $this->assertSame('{"alive":{},"net_limit":true,"allow":{"1":{"4":["1.1.1.0/24","2.2.2.0/24","3.3.3.0/24"]}}}',
            stripslashes($this->controller()->alivelist(new Request())->getContent()));
        config(['online_limit.mode' => 'record']);
        $this->assertSame('{"alive":{}}', $this->controller()->alivelist(new Request())->getContent());
    }

    public function testRelayIpIsNotCounted()
    {
        $rows = $online = [];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ['id' => $i, 'plan_id' => $i === 1 ? 4 : 5];
            $online[$i] = $i === 1 ? ['1.1.1.1', '2.2.2.2', '3.3.3.3', '9.9.9.9'] : ['9.9.9.9'];
        }
        DB::table('v2_user')->insert($rows);
        $this->runMinutes(20, $online, time());
        $this->assertSame([], $this->log);
    }

    public function testOffDoesNothing()
    {
        config(['online_limit.mode' => 'off']);
        Schema::drop('v2_user'); // 碰数据库就会报错
        $this->assertSame(0, $this->artisan('check:onlineLimit')->run());
        Cache::put('ALIVE_LIST', [], 60);
        $this->assertSame('{"alive":{}}', $this->controller()->alivelist(new Request())->getContent());
    }

    public function testAliveStillStores()
    {
        config(['v2board.device_limit_mode' => 1]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"1":["1.1.1.1","2.2.2.2"]}');
        Cache::put('ALIVE_IP_USER_1', ['vless9' => ['aliveips' => ['1.1.1.1'], 'lastupdateAt' => time()], 'alive_ip' => 1], 120);
        $this->assertSame('{"data":true}', $this->controller()->alive($request)->getContent());
        $data = Cache::get('ALIVE_IP_USER_1');
        $this->assertSame(2, $data['alive_ip']);
        $this->assertSame(['1.1.1.1', '2.2.2.2'], $data['vless7']['aliveips']);
        $this->assertTrue(Cache::lock('ALIVE_IP_LOCK', 1)->get()); // 用完已释放

        // 锁一直被占：等 3 秒后照常写入
        Cache::forget('ALIVE_IP_USER_1');
        Cache::lock('ALIVE_IP_LOCK', 60)->forceRelease();
        Cache::lock('ALIVE_IP_LOCK', 60)->get();
        $this->controller()->alive($request);
        $this->assertSame(2, Cache::get('ALIVE_IP_USER_1')['alive_ip']);
    }

    public function testConfigFile()
    {
        $load = function (array $env) {
            foreach ($env as $k => $v) $_SERVER[$k] = $_ENV[$k] = $v;
            $c = require base_path('config/online_limit.php');
            foreach ($env as $k => $v) unset($_SERVER[$k], $_ENV[$k]);
            return $c;
        };
        $this->assertSame(['mode' => 'off', 'plans' => [], 'after' => 600, 'shared_users' => 5, 'ignore' => []], $load([]));
        $c = $load(['ONLINE_LIMIT_MODE' => 'Record', 'ONLINE_LIMIT_PLANS' => '4:3, 5:5,x:1,6:0', 'ONLINE_LIMIT_IGNORE' => '1.1.1.1, 2.2.2.0/24']);
        $this->assertSame(['record', [4 => 3, 5 => 5], ['1.1.1.1', '2.2.2.0/24']], [$c['mode'], $c['plans'], $c['ignore']]);
        $this->assertSame('off', $load(['ONLINE_LIMIT_MODE' => 'on'])['mode']);
    }
}
