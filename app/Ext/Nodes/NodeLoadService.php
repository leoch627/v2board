<?php

namespace App\Ext\Nodes;

use App\Ext\Settings\NodesSettings;
use App\Models\ExtNodeLoad;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * Node load reports (CPU / memory / swap / disk), as sent by Xboard-compatible
 * backends to /api/v1/server/UniProxy/status:
 *   {"cpu": 12.5, "mem": {"total": .., "used": ..}, "swap": {..}, "disk": {..}}
 * The latest report is cached; samples are stored at most once per sample interval.
 */
class NodeLoadService
{
    public static function lastReportKey(string $type, $id): string
    {
        return 'EXT_NODE_LOAD_AT_' . strtoupper($type) . '_' . (int)$id;
    }

    public static function currentKey(string $type, $id): string
    {
        return 'EXT_NODE_LOAD_' . strtoupper($type) . '_' . (int)$id;
    }

    /** Validate and store one report. Returns the normalized status. */
    public static function report(string $type, int $id, array $data, ?int $now = null): array
    {
        $now = $now ?? time();
        // also accept flat keys (mem_total, mem_used, ...)
        foreach (['mem', 'swap', 'disk'] as $part) {
            if (!isset($data[$part]) || !is_array($data[$part])) {
                $data[$part] = [
                    'total' => $data[$part . '_total'] ?? 0,
                    'used' => $data[$part . '_used'] ?? 0,
                ];
            }
        }
        $validator = Validator::make($data, [
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'nullable|integer|min:0',
            'swap.used' => 'nullable|integer|min:0',
            'disk.total' => 'nullable|integer|min:0',
            'disk.used' => 'nullable|integer|min:0',
        ]);
        $validator->validate();
        $status = [
            'cpu' => round((float)$data['cpu'], 2),
            'mem_total' => (int)$data['mem']['total'],
            'mem_used' => (int)$data['mem']['used'],
            'swap_total' => (int)($data['swap']['total'] ?? 0),
            'swap_used' => (int)($data['swap']['used'] ?? 0),
            'disk_total' => (int)($data['disk']['total'] ?? 0),
            'disk_used' => (int)($data['disk']['used'] ?? 0),
            'online' => self::online($type, $id),
            'recorded_at' => $now,
        ];
        Cache::put(self::currentKey($type, $id), $status, 3600);
        Cache::put(self::lastReportKey($type, $id), $now, 3600);

        $interval = max(10, NodesSettings::int('node_load_sample_seconds'));
        $sampleKey = 'EXT_NODE_LOAD_SAMPLE_' . strtoupper($type) . '_' . $id;
        if (Cache::add($sampleKey, $now, $interval)) {
            ExtNodeLoad::create(array_merge($status, ['server_type' => $type, 'server_id' => $id]));
        }
        return $status;
    }

    public static function current(string $type, $id): ?array
    {
        $status = Cache::get(self::currentKey($type, $id));
        return is_array($status) ? self::withPercent($status) : null;
    }

    public static function withPercent(array $s): array
    {
        $s['mem_percent'] = self::percent($s['mem_used'] ?? 0, $s['mem_total'] ?? 0);
        $s['swap_percent'] = self::percent($s['swap_used'] ?? 0, $s['swap_total'] ?? 0);
        $s['disk_percent'] = self::percent($s['disk_used'] ?? 0, $s['disk_total'] ?? 0);
        return $s;
    }

    public static function percent($used, $total): ?float
    {
        return $total > 0 ? round($used * 100 / $total, 2) : null;
    }

    /**
     * Samples of one node in [from, to], averaged into at most $points buckets.
     * @return array of {t, cpu, mem, swap, disk, online} (percentages)
     */
    public static function series(string $type, int $id, int $from, int $to, int $points = 240): array
    {
        $rows = ExtNodeLoad::where('server_type', $type)
            ->where('server_id', $id)
            ->whereBetween('recorded_at', [$from, $to])
            ->orderBy('recorded_at')
            ->get();
        $bucket = max(1, (int)ceil(($to - $from + 1) / max(1, $points)));
        $buckets = [];
        foreach ($rows as $row) {
            $key = intdiv($row->recorded_at - $from, $bucket);
            $buckets[$key][] = self::withPercent($row->toArray());
        }
        $series = [];
        foreach ($buckets as $key => $items) {
            $avg = function ($field) use ($items) {
                $values = array_values(array_filter(array_column($items, $field), function ($v) {
                    return $v !== null;
                }));
                return $values ? round(array_sum($values) / count($values), 2) : null;
            };
            $series[] = [
                't' => $from + $key * $bucket,
                'cpu' => $avg('cpu'),
                'mem' => $avg('mem_percent'),
                'swap' => $avg('swap_percent'),
                'disk' => $avg('disk_percent'),
                'online' => $avg('online'),
            ];
        }
        return $series;
    }

    private static function online(string $type, int $id): ?int
    {
        $v = Cache::get(CacheKey::get('SERVER_' . strtoupper($type) . '_ONLINE_USER', $id));
        return is_numeric($v) ? (int)$v : null;
    }
}
