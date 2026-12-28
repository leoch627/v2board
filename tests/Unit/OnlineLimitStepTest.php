<?php

namespace Tests\Unit;

use App\Services\OnlineLimitService as Limit;
use PHPUnit\Framework\TestCase;

class OnlineLimitStepTest extends TestCase
{
    /** 每分钟一步，$timeline 是每步在线的网段 */
    private function play(array $timeline, array $state = [], int $now = 0, int $limit = 3): array
    {
        foreach ($timeline as $present) {
            $state = Limit::step($state, $present, $limit, 600, $now);
            $now += 60;
        }
        return $state;
    }

    public function testFullIsNotOver()
    {
        // 换节点、重连不改变网段
        $s = $this->play(array_fill(0, 60, ['a', 'b', 'c']));
        $this->assertFalse($s['blocked']);
        $this->assertNull($s['extra_since']);
        $this->assertSame(['a', 'b', 'c'], array_keys($s['seats']));
    }

    public function testWifiToMobile()
    {
        $s = $this->play([['a', 'b', 'c'], ['a', 'b', 'c', 'd'], ['a', 'b', 'c', 'd'], ['b', 'c', 'd']]);
        $this->assertSame(['b', 'c', 'd'], array_keys($s['seats']));
        $this->assertSame([], $s['waiting']);
        $s = $this->play(array_fill(0, 5, ['b', 'c', 'd']), $s, 240);
        $this->assertNull($s['extra_since']);
        $this->assertFalse($s['blocked']);
    }

    public function testShortSpikesDoNotAddUp()
    {
        $spike = array_merge(array_fill(0, 9, ['a', 'b', 'c', 'd']), array_fill(0, 5, ['a', 'b', 'c']));
        $s = $this->play(array_merge($spike, $spike, $spike));
        $this->assertFalse($s['blocked']);
    }

    public function testSustained()
    {
        $four = ['a', 'b', 'c', 'd'];
        $this->assertFalse($this->play(array_fill(0, 10, $four))['blocked']);
        $s = $this->play(array_fill(0, 11, $four));
        $this->assertTrue($s['blocked']);
        $this->assertSame(600, $s['blocked_at']);
        $this->assertSame(4, $s['peak']);
        $this->assertSame(['a', 'b', 'c'], array_keys($s['seats']));
        // 中断 2 分钟仍算连续
        $gap = array_merge(array_fill(0, 5, $four), array_fill(0, 2, ['a', 'b', 'c']), array_fill(0, 4, $four));
        $this->assertTrue($this->play($gap)['blocked']);
    }

    public function testEnforcePersistsWhileFull()
    {
        $s = $this->play(array_fill(0, 11, ['a', 'b', 'c', 'd']));
        // 被拒的 d 不再上报
        $s = $this->play(array_fill(0, 60, ['a', 'b', 'c']), $s, 660);
        $this->assertTrue($s['blocked']);
        $s = $this->play([['a', 'b']], $s, 4260);
        $this->assertFalse($s['blocked']);
        $this->assertNull($s['extra_since']);
        // 重新计时
        $s = $this->play(array_fill(0, 10, ['a', 'b', 'c', 'd']), $s, 4320);
        $this->assertFalse($s['blocked']);
        $this->assertTrue($this->play([['a', 'b', 'c', 'd']], $s, 4920)['blocked']);
    }

    public function testPromotionOnVacancy()
    {
        $s = $this->play([['a', 'b', 'c', 'd'], ['e', 'a', 'b', 'c', 'd']]);
        $s = $this->play(array_fill(0, 9, ['e', 'a', 'b', 'c', 'd']), $s, 120);
        $this->assertTrue($s['blocked']);
        $s = $this->play([['e', 'b', 'c', 'd']], $s, 660);
        $this->assertSame(['b', 'c', 'd'], array_keys($s['seats'])); // d 比 e 先来
        $this->assertSame(['e'], array_keys($s['waiting']));
        $this->assertTrue($s['blocked']);
    }

    public function testNets()
    {
        $this->assertSame('1.2.3.4', Limit::normalize('::ffff:1.2.3.4'));
        $this->assertNull(Limit::normalize('nonsense'));
        $nets = Limit::nets(['1.2.3.4', '1.2.3.9', '10.0.0.1', '127.0.0.1', '9.9.9.9', '8.8.8.8', '2400:1:2:3::1', '2400:1:2:3:4::5', '2400:1:2:4::5', 'fe80::1'],
            ['8.8.8.8' => 5], ['9.9.9.0/24']);
        $this->assertSame([4 => ['1.2.3.0/24'], 6 => ['2400:1:2:3::/64', '2400:1:2:4::/64']], $nets);
    }

    public function testCollectAndShared()
    {
        $seen = Limit::collect([
            'vless1' => ['aliveips' => ['1.1.1.1_1', '::ffff:1.1.1.1'], 'lastupdateAt' => 1000],
            'vless2' => ['aliveips' => ['2.2.2.2'], 'lastupdateAt' => 800],
            'alive_ip' => 2,
        ], 1000);
        $this->assertSame(['ips' => ['1.1.1.1' => true], 'nodes' => 1], $seen);
        $this->assertSame(['ips' => [], 'nodes' => 0], Limit::collect(null, 1000));
        $this->assertSame([], Limit::sharedIps(array_fill(0, 4, $seen), 5));
        $this->assertSame(['1.1.1.1' => 5], Limit::sharedIps(array_fill(0, 5, $seen), 5));
    }
}
