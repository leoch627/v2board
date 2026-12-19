<?php

namespace App\Ext\Nodes;

use App\Models\ServerAnytls;
use App\Models\ServerHysteria;
use App\Models\ServerShadowsocks;
use App\Models\ServerTrojan;
use App\Models\ServerTuic;
use App\Models\ServerV2node;
use App\Models\ServerVless;
use App\Models\ServerVmess;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

/** The node (server) tables of this fork and their heartbeat cache keys. */
class NodeRegistry
{
    const TYPES = [
        'shadowsocks' => ServerShadowsocks::class,
        'vmess' => ServerVmess::class,
        'trojan' => ServerTrojan::class,
        'tuic' => ServerTuic::class,
        'hysteria' => ServerHysteria::class,
        'vless' => ServerVless::class,
        'anytls' => ServerAnytls::class,
        'v2node' => ServerV2node::class,
    ];

    const ALIASES = ['v2ray' => 'vmess', 'hysteria2' => 'hysteria'];

    public static function types(): array
    {
        return array_keys(self::TYPES);
    }

    public static function normalize($type): ?string
    {
        $type = strtolower(trim((string)$type));
        $type = self::ALIASES[$type] ?? $type;
        return isset(self::TYPES[$type]) ? $type : null;
    }

    /** @return string|null model class */
    public static function model(string $type): ?string
    {
        $type = self::normalize($type);
        return $type ? self::TYPES[$type] : null;
    }

    public static function find(string $type, $id)
    {
        $class = self::model($type);
        return $class ? $class::find((int)$id) : null;
    }

    public static function key(string $type, $id): string
    {
        return $type . ':' . (int)$id;
    }

    /**
     * Parse "type:id" strings (or [type, id] / {type, id}) into [[type, id], ...]; invalid entries are dropped.
     */
    public static function parseRefs($refs): array
    {
        $out = [];
        foreach ((array)$refs as $ref) {
            if (is_string($ref) && strpos($ref, ':') !== false) {
                [$type, $id] = explode(':', $ref, 2);
            } elseif (is_array($ref)) {
                $type = $ref['type'] ?? $ref[0] ?? null;
                $id = $ref['id'] ?? $ref[1] ?? null;
            } else {
                continue;
            }
            $type = self::normalize($type);
            if (!$type || !is_numeric($id) || (int)$id <= 0) continue;
            $out[self::key($type, $id)] = [$type, (int)$id];
        }
        return array_values($out);
    }

    /**
     * Light list of every node: type, id, name, host, parent_id, show, rate, tags, group_id, sort.
     * @param bool $parentsOnly skip child nodes (they share the parent's heartbeat)
     */
    public static function all(bool $parentsOnly = false): array
    {
        $nodes = [];
        foreach (self::TYPES as $type => $class) {
            $query = $class::query()->select(['id', 'name', 'host', 'parent_id', 'show', 'rate', 'tags', 'group_id', 'sort']);
            if ($parentsOnly) $query->whereNull('parent_id');
            foreach ($query->get() as $model) {
                $row = $model->toArray();
                $row['type'] = $type;
                $nodes[] = $row;
            }
        }
        usort($nodes, function ($a, $b) {
            return [$a['sort'] ?? PHP_INT_MAX, $a['type'], $a['id']] <=> [$b['sort'] ?? PHP_INT_MAX, $b['type'], $b['id']];
        });
        return $nodes;
    }

    /** name per "type:id" for all nodes */
    public static function names(): array
    {
        $names = [];
        foreach (self::TYPES as $type => $class) {
            foreach ($class::query()->pluck('name', 'id') as $id => $name) {
                $names[self::key($type, $id)] = $name;
            }
        }
        return $names;
    }

    /** Heartbeat timestamps cached by the server API: check (users pulled), push (traffic), load (status report), online. */
    public static function heartbeat(string $type, $id): array
    {
        $upper = strtoupper($type);
        return [
            'check' => self::intOrNull(Cache::get(CacheKey::get("SERVER_{$upper}_LAST_CHECK_AT", $id))),
            'push' => self::intOrNull(Cache::get(CacheKey::get("SERVER_{$upper}_LAST_PUSH_AT", $id))),
            'load' => self::intOrNull(Cache::get(NodeLoadService::lastReportKey($type, $id))),
            'online' => self::intOrNull(Cache::get(CacheKey::get("SERVER_{$upper}_ONLINE_USER", $id))),
        ];
    }

    private static function intOrNull($v): ?int
    {
        return is_numeric($v) ? (int)$v : null;
    }
}
