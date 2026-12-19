<?php

namespace App\Ext\Nodes;

use App\Ext\Settings\NodesSettings;
use App\Models\ExtStatUserNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-user per-node daily traffic (v2_stat_user in this fork has no server
 * columns, so the extension keeps its own table). Raw u/d as reported by the
 * node; "charged" = (u + d) * node rate, which is what counts against the plan.
 */
class UserNodeTraffic
{
    const MAX_RANGE_DAYS = 366;

    /** Called from UserService::trafficFetch for every node push. */
    public static function capture(array $server, string $protocol, array $data): void
    {
        if (!NodesSettings::on('node_user_stat_enable') || empty($data) || empty($server['id'])) {
            return;
        }
        $type = NodeRegistry::normalize($protocol);
        if (!$type) return;
        try {
            RecordUserNodeTrafficJob::dispatch($data, $type, (int)$server['id'], $server['rate'] ?? 1, strtotime(date('Y-m-d')));
        } catch (\Throwable $e) {
            // never break the node push because of statistics
            \Illuminate\Support\Facades\Log::warning('node user stat dispatch failed: ' . $e->getMessage());
        }
    }

    /** @param array $data [user_id => [u, d]] */
    public static function record(array $data, string $type, int $serverId, $rate, int $recordAt): void
    {
        $rate = is_numeric($rate) ? round((float)$rate, 2) : 1.0;
        $now = time();
        $rows = [];
        foreach ($data as $userId => $traffic) {
            if (!is_numeric($userId) || !is_array($traffic)) continue;
            $u = (int)($traffic[0] ?? 0);
            $d = (int)($traffic[1] ?? 0);
            if ($u <= 0 && $d <= 0) continue;
            $rows[] = [(int)$userId, $type, $serverId, $rate, max(0, $u), max(0, $d), $recordAt, $now, $now];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?)'));
            $bindings = array_merge(...$chunk);
            DB::statement(
                'INSERT INTO `v2_ext_stat_user_node` (`user_id`,`server_type`,`server_id`,`server_rate`,`u`,`d`,`record_at`,`created_at`,`updated_at`) VALUES '
                . $placeholders
                . ' ON DUPLICATE KEY UPDATE `u` = `u` + VALUES(`u`), `d` = `d` + VALUES(`d`), `updated_at` = VALUES(`updated_at`)',
                $bindings
            );
        }
    }

    /**
     * Validate a range request: period day|month, start/end Y-m-d (default: last 30 days / this year by month).
     * @return array [period, startTs, endTs(exclusive)]
     */
    public static function range(array $input): array
    {
        $validator = validator($input, [
            'period' => 'nullable|in:day,month',
            'start' => 'nullable|date_format:Y-m-d',
            'end' => 'nullable|date_format:Y-m-d',
        ]);
        $validator->validate();
        $period = $input['period'] ?? 'day';
        $today = strtotime(date('Y-m-d'));
        $end = !empty($input['end']) ? strtotime($input['end']) : $today;
        if (!empty($input['start'])) {
            $start = strtotime($input['start']);
        } else {
            $start = $period === 'month' ? strtotime(date('Y-m-01', strtotime('-5 months', $end))) : strtotime('-29 days', $end);
        }
        if ($start > $end) {
            throw ValidationException::withMessages(['start' => '开始日期不能晚于结束日期']);
        }
        if (($end - $start) / 86400 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['start' => '查询范围不能超过 ' . self::MAX_RANGE_DAYS . ' 天']);
        }
        return [$period, $start, strtotime('+1 day', $end)];
    }

    /**
     * Traffic of one user by node in [start, end), with per-day or per-month rows.
     */
    public static function forUser(int $userId, string $period, int $start, int $end): array
    {
        $rows = ExtStatUserNode::where('user_id', $userId)
            ->where('record_at', '>=', $start)
            ->where('record_at', '<', $end)
            ->groupBy('record_at', 'server_type', 'server_id')
            ->select([
                'record_at', 'server_type', 'server_id',
                DB::raw('SUM(u) AS u'), DB::raw('SUM(d) AS d'),
                DB::raw('SUM((u + d) * server_rate) AS charged'),
            ])
            ->get();
        $names = NodeRegistry::names();
        $nodes = [];
        $periods = [];
        $total = ['u' => 0, 'd' => 0, 'total' => 0, 'charged' => 0];
        foreach ($rows as $row) {
            $key = NodeRegistry::key($row->server_type, $row->server_id);
            $u = (int)$row->u;
            $d = (int)$row->d;
            $charged = (int)round((float)$row->charged);
            if (!isset($nodes[$key])) {
                $nodes[$key] = [
                    'server_type' => $row->server_type,
                    'server_id' => (int)$row->server_id,
                    'name' => $names[$key] ?? null,
                    'u' => 0, 'd' => 0, 'total' => 0, 'charged' => 0,
                ];
            }
            $nodes[$key]['u'] += $u;
            $nodes[$key]['d'] += $d;
            $nodes[$key]['total'] += $u + $d;
            $nodes[$key]['charged'] += $charged;

            $label = $period === 'month' ? date('Y-m', $row->record_at) : date('Y-m-d', $row->record_at);
            $pk = $label . '|' . $key;
            if (!isset($periods[$pk])) {
                $periods[$pk] = [
                    'date' => $label,
                    'server_type' => $row->server_type,
                    'server_id' => (int)$row->server_id,
                    'u' => 0, 'd' => 0, 'total' => 0, 'charged' => 0,
                ];
            }
            $periods[$pk]['u'] += $u;
            $periods[$pk]['d'] += $d;
            $periods[$pk]['total'] += $u + $d;
            $periods[$pk]['charged'] += $charged;

            $total['u'] += $u;
            $total['d'] += $d;
            $total['total'] += $u + $d;
            $total['charged'] += $charged;
        }
        $nodes = array_values($nodes);
        usort($nodes, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });
        $periods = array_values($periods);
        usort($periods, function ($a, $b) {
            return [$b['date'], $b['total']] <=> [$a['date'], $a['total']];
        });
        return [
            'period' => $period,
            'start' => date('Y-m-d', $start),
            'end' => date('Y-m-d', $end - 86400),
            'nodes' => $nodes,
            'rows' => $periods,
            'total' => $total,
        ];
    }

    /** Top users of one node in [start, end). */
    public static function topUsers(string $type, int $serverId, int $start, int $end, int $limit = 50): array
    {
        return ExtStatUserNode::where('v2_ext_stat_user_node.server_type', $type)
            ->where('v2_ext_stat_user_node.server_id', $serverId)
            ->where('record_at', '>=', $start)
            ->where('record_at', '<', $end)
            ->leftJoin('v2_user', 'v2_user.id', '=', 'v2_ext_stat_user_node.user_id')
            ->groupBy('v2_ext_stat_user_node.user_id', 'v2_user.email')
            ->select([
                'v2_ext_stat_user_node.user_id', 'v2_user.email',
                DB::raw('SUM(v2_ext_stat_user_node.u) AS u'), DB::raw('SUM(v2_ext_stat_user_node.d) AS d'),
                DB::raw('SUM(v2_ext_stat_user_node.u + v2_ext_stat_user_node.d) AS total'),
            ])
            ->orderByDesc('total')
            ->limit($limit)
            ->get()
            ->map(function ($r) {
                return ['user_id' => (int)$r->user_id, 'email' => $r->email, 'u' => (int)$r->u, 'd' => (int)$r->d, 'total' => (int)$r->total];
            })
            ->all();
    }
}
