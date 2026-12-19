<?php

namespace App\Ext\Account;

use App\Models\User;
use App\Services\ServerService;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

/**
 * Online devices (#18).
 *
 * What the node protocol offers (UniProxyController): nodes POST /server/UniProxy/alive
 * with {user_id: ["ip", "ip_suffix", ...]} every push interval; the panel keeps
 * Cache 'ALIVE_IP_USER_<id>' = {"<type><node_id>": {aliveips: [...], lastupdateAt: ts}, ..., alive_ip: n}
 * for 120 s, and nodes read GET /server/UniProxy/alivelist (counts only) to enforce
 * device limits. Nodes pull the user list (id, uuid, speed_limit, device_limit) from
 * GET /server/UniProxy/user. There is NO per-IP or per-connection kick in the protocol.
 *
 * So "log out all devices" = give the user a new uuid (the subscription token is kept,
 * unlike /user/resetSecurity). On their next user sync (pull_interval, 60 s by default)
 * nodes drop the old uuid, which ends its connections; the user's own clients reconnect
 * after updating the subscription (same URL). If the subscription URL itself leaked,
 * the user should reset it (existing "重置订阅链接").
 */
class OnlineDeviceService
{
    const TYPES = ['v2node', 'shadowsocks', 'vmess', 'trojan', 'tuic', 'hysteria', 'vless', 'anytls'];

    public static function cacheKey(int $userId): string
    {
        return 'ALIVE_IP_USER_' . $userId;
    }

    public function list(int $userId): array
    {
        $data = Cache::get(self::cacheKey($userId));
        $devices = [];
        $names = [];
        $serverService = new ServerService();
        if (is_array($data)) {
            foreach ($data as $nodeKey => $entry) {
                if ($nodeKey === 'alive_ip' || !is_array($entry) || !isset($entry['aliveips']) || !is_array($entry['aliveips'])) {
                    continue;
                }
                $type = null;
                $nodeId = null;
                if (preg_match('/^(' . implode('|', self::TYPES) . ')(\d+)$/', (string)$nodeKey, $m)) {
                    $type = $m[1];
                    $nodeId = (int)$m[2];
                }
                if ($type !== null && !array_key_exists($nodeKey, $names)) {
                    $server = $serverService->getServer($nodeId, $type);
                    $names[$nodeKey] = $server ? (string)$server->name : null;
                }
                foreach ($entry['aliveips'] as $raw) {
                    if (!is_string($raw) && !is_numeric($raw)) continue;
                    $ip = explode('_', (string)$raw)[0];
                    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) continue;
                    $devices[] = [
                        'ip' => $ip,
                        'node_type' => $type,
                        'node_id' => $nodeId,
                        'node_name' => $type !== null ? ($names[$nodeKey] ?? null) : null,
                        'last_seen_at' => isset($entry['lastupdateAt']) ? (int)$entry['lastupdateAt'] : null,
                    ];
                }
            }
        }
        usort($devices, function ($a, $b) {
            return [$b['last_seen_at'], $a['ip']] <=> [$a['last_seen_at'], $b['ip']];
        });
        return [
            'alive_ip' => is_array($data) ? (int)($data['alive_ip'] ?? 0) : 0,
            'distinct_ip' => count(array_unique(array_column($devices, 'ip'))),
            'devices' => $devices,
        ];
    }

    /** Gives the user a new uuid (token unchanged) and forgets the cached online IPs. */
    public function logoutAll(User $user): void
    {
        $user->uuid = Helper::guid(true);
        if (!$user->save()) {
            throw new \RuntimeException('save failed');
        }
        Cache::forget(self::cacheKey((int)$user->id));
    }
}
