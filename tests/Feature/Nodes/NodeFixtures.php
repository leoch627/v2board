<?php

namespace Tests\Feature\Nodes;

use App\Ext\Nodes\NodeRegistry;
use App\Models\ServerGroup;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

/** Helpers to create nodes of every type and fake their heartbeat. */
trait NodeFixtures
{
    protected function group(string $name = 'G'): ServerGroup
    {
        $group = new ServerGroup();
        $group->name = $name . uniqid();
        $group->save();
        return $group;
    }

    protected function makeNode(string $type, array $attributes = [])
    {
        $base = [
            'group_id' => [(string)($attributes['_group'] ?? $this->defaultGroupId())],
            'name' => $type . '-node-' . uniqid(),
            'host' => 'node.example.com',
            'port' => '443',
            'server_port' => 443,
            'rate' => '1',
            'show' => 1,
        ];
        $extra = [
            'shadowsocks' => ['cipher' => 'aes-128-gcm'],
            'vmess' => ['network' => 'tcp', 'tls' => 0],
            'trojan' => ['network' => 'tcp'],
            'tuic' => [],
            'hysteria' => ['version' => 2, 'up_mbps' => 100, 'down_mbps' => 100],
            'vless' => ['tls' => 0, 'network' => 'tcp'],
            'anytls' => [],
            'v2node' => ['protocol' => 'vless', 'tls' => 0, 'network' => 'tcp', 'up_mbps' => 0, 'down_mbps' => 0],
        ][$type];
        unset($attributes['_group']);
        $class = NodeRegistry::model($type);
        $node = new $class();
        foreach (array_merge($base, $extra, $attributes) as $k => $v) {
            $node->{$k} = $v;
        }
        $node->save();
        return $node->fresh();
    }

    private $defaultGroup;

    protected function defaultGroupId(): int
    {
        if (!$this->defaultGroup) $this->defaultGroup = $this->group();
        return $this->defaultGroup->id;
    }

    protected function heartbeat(string $type, int $id, ?int $checkAt, ?int $pushAt = null): void
    {
        $upper = strtoupper($type);
        $checkKey = CacheKey::get("SERVER_{$upper}_LAST_CHECK_AT", $id);
        $pushKey = CacheKey::get("SERVER_{$upper}_LAST_PUSH_AT", $id);
        $checkAt === null ? Cache::forget($checkKey) : Cache::put($checkKey, $checkAt, 3600);
        $pushAt === null ? Cache::forget($pushKey) : Cache::put($pushKey, $pushAt, 3600);
    }
}
