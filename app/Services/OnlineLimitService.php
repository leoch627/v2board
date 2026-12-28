<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 按套餐限制同时在线。每分钟由 check:onlineLimit 执行，数据来自节点上报的在线 IP。
 * IPv4 按 /24、IPv6 按 /64 算一个网段，两种地址分开计数，双栈设备只算一台。
 * record 模式只写日志；enforce 模式把已占名额的网段交给节点，由节点拒绝名单外的新网段。
 */
class OnlineLimitService
{
    const ALLOW_KEY = 'ONLINE_LIMIT_ALLOW';
    const STATE_PREFIX = 'ONLINE_LIMIT_USER_';
    const STATE_TTL = 3600;
    const ALLOW_TTL = 180;
    // 节点每 60 秒上报一次，超过这个时间的不算在线
    const FRESH = 120;
    // 超限中断不到这么久，仍算连续
    const GAP = 180;
    const LOG_MAX_BYTES = 5242880;

    public function run(?int $now = null)
    {
        $mode = config('online_limit.mode', 'off');
        $plans = (array)config('online_limit.plans', []);
        if (!in_array($mode, ['record', 'enforce'], true)) return;

        $users = User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                    ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->select(['id', 'plan_id'])
            ->get();
        $now = $now ?? time();

        $online = [];
        foreach ($users->pluck('id')->chunk(500) as $ids) {
            $keys = $ids->map(function ($id) {
                return 'ALIVE_IP_USER_' . $id;
            })->values()->all();
            foreach (Cache::many($keys) as $key => $data) {
                $seen = self::collect($data, $now);
                if ($seen['ips']) $online[(int)substr($key, strlen('ALIVE_IP_USER_'))] = $seen;
            }
        }
        $ignored = self::sharedIps($online, (int)config('online_limit.shared_users', 5));

        $allow = [];
        foreach ($users as $user) {
            $limit = (int)($plans[$user->plan_id] ?? 0);
            if ($limit <= 0) continue;
            $key = self::STATE_PREFIX . $user->id;
            $old = Cache::get($key);
            $old = is_array($old) ? $old : [];
            $seen = $online[$user->id] ?? ['ips' => [], 'nodes' => 0];
            if (!$old && !$seen['ips']) continue;

            $nets = self::nets(array_keys($seen['ips']), $ignored, (array)config('online_limit.ignore', []));
            $new = [];
            foreach ([4, 6] as $family) {
                $before = $old[$family] ?? [];
                $state = self::step($before, $nets[$family], $limit, (int)config('online_limit.after', 600), $now);
                $this->logChange($before, $state, [
                    'mode' => $mode,
                    'uid' => (int)$user->id,
                    'plan_id' => (int)$user->plan_id,
                    'limit' => $limit,
                    'family' => $family,
                ], $seen['nodes'], $now);
                if ($state['blocked']) $allow[$user->id][$family] = array_map('strval', array_keys($state['seats']));
                if ($state['seats'] || $state['extra_since'] !== null) $new[$family] = $state;
            }
            if ($new) {
                Cache::put($key, $new, self::STATE_TTL);
            } elseif ($old) {
                Cache::forget($key);
            }
        }

        if ($mode === 'enforce') {
            Cache::put(self::ALLOW_KEY, $allow, self::ALLOW_TTL);
        }
    }

    /**
     * 某个用户、某种地址的名额推进一步，不读写任何外部数据。
     *
     * @param array $state 上一次的返回值，第一次传 []
     * @param array $present 现在在线的网段
     * @return array seats / waiting（网段 => 首次出现时间）、extra_since、extra_last、blocked、blocked_at、peak
     */
    public static function step(array $state, array $present, int $limit, int $after, int $now): array
    {
        $state += ['seats' => [], 'waiting' => [], 'extra_since' => null, 'extra_last' => null, 'blocked' => false, 'blocked_at' => null, 'peak' => 0];
        $present = array_values(array_unique($present));

        // 离线的让出名额，空位按首次出现的先后补上
        $seats = array_intersect_key($state['seats'], array_flip($present));
        $waiting = [];
        foreach ($present as $net) {
            if (!isset($seats[$net])) $waiting[$net] = $state['waiting'][$net] ?? $now;
        }
        asort($waiting);
        foreach ($waiting as $net => $since) {
            if (count($seats) >= $limit) break;
            $seats[$net] = $since;
            unset($waiting[$net]);
        }
        $state['seats'] = $seats;
        $state['waiting'] = $waiting;

        if (count($seats) < $limit) {
            // 有空位时不可能还有排队的；重新超限要从头计时
            if ($state['blocked']) {
                $state['blocked'] = false;
                $state['extra_since'] = null;
            }
        }
        if ($waiting) {
            $state['extra_since'] = $state['extra_since'] ?? $now;
            $state['extra_last'] = $now;
            if (!$state['blocked'] && $now - $state['extra_since'] >= $after) {
                $state['blocked'] = true;
                $state['blocked_at'] = $now;
                $state['peak'] = 0;
            }
        } elseif (!$state['blocked'] && $now - (int)$state['extra_last'] > self::GAP) {
            // 已拦截时，被拒的网段不会再出现在上报里，所以名额占满期间保持拦截
            $state['extra_since'] = null;
        }
        if ($state['blocked']) $state['peak'] = max($state['peak'], count($present));
        return $state;
    }

    /** 从在线缓存取出还有效的 IP 和节点数 */
    public static function collect($data, int $now): array
    {
        $ips = [];
        $nodes = 0;
        foreach (is_array($data) ? $data : [] as $entry) {
            if (!is_array($entry) || empty($entry['aliveips']) || !is_array($entry['aliveips'])) continue;
            if ($now - ($entry['lastupdateAt'] ?? 0) > self::FRESH) continue;
            $nodes++;
            foreach ($entry['aliveips'] as $ip) {
                $ip = self::normalize(explode('_', (string)$ip)[0]);
                if ($ip !== null) $ips[$ip] = true;
            }
        }
        return ['ips' => $ips, 'nodes' => $nodes];
    }

    /** 统一写法，IPv4 映射的 IPv6 还原成 IPv4 */
    public static function normalize(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return null;
        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) $bin = substr($bin, 12);
        return inet_ntop($bin);
    }

    /** 多个用户同时使用的 IP */
    public static function sharedIps(array $online, int $users): array
    {
        if ($users <= 0) return [];
        $count = [];
        foreach ($online as $seen) {
            foreach ($seen['ips'] as $ip => $_) $count[$ip] = ($count[$ip] ?? 0) + 1;
        }
        return array_filter($count, function ($n) use ($users) {
            return $n >= $users;
        });
    }

    /** IP 归到网段，按 IPv4 / IPv6 分开 */
    public static function nets(array $ips, array $shared, array $ignore): array
    {
        $nets = [4 => [], 6 => []];
        foreach ($ips as $ip) {
            if (isset($shared[$ip]) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) continue;
            if ($ignore && IpUtils::checkIp($ip, $ignore)) continue;
            $bin = inet_pton($ip);
            if (strlen($bin) === 4) {
                $nets[4][inet_ntop(substr($bin, 0, 3) . "\0") . '/24'] = true;
            } else {
                $nets[6][inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64'] = true;
            }
        }
        return [4 => array_keys($nets[4]), 6 => array_keys($nets[6])];
    }

    /** 开始和结束超限各记一行，不含 IP 和邮箱 */
    private function logChange(array $before, array $state, array $info, int $nodes, int $now)
    {
        $was = $before['blocked'] ?? false;
        if ($was === $state['blocked']) return;
        if ($state['blocked']) {
            $row = ['event' => 'start', 'nets' => count($state['seats']) + count($state['waiting']), 'nodes' => $nodes];
        } else {
            $row = [
                'event' => 'end',
                'duration' => $now - (int)$before['blocked_at'],
                // 最后一次真正看到多余网段，距开始超限的秒数
                'over' => (int)$before['extra_last'] - (int)$before['extra_since'],
                'peak' => $before['peak'],
            ];
        }
        $this->write(['time' => date('Y-m-d H:i:s', $now)] + $row + $info);
    }

    protected function write(array $row)
    {
        try {
            $file = storage_path('logs/online-limit.log');
            clearstatcache(true, $file);
            if (is_file($file) && filesize($file) > self::LOG_MAX_BYTES) @rename($file, $file . '.1');
            @file_put_contents($file, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // 日志写不进去不影响计算
        }
    }
}
