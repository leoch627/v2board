<?php

namespace App\Ext\Nodes;

use App\Ext\Settings\NodesSettings;
use App\Models\ExtNodeLoad;
use App\Models\ExtNodeState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/**
 * Node offline/recovery and load alerts. Run every minute by `nodes:check`
 * (and by `check:server` when the feature is enabled).
 *
 * State lives in v2_ext_node_state, so every transition (online -> offline,
 * offline -> online, normal -> overloaded, overloaded -> normal) is handled
 * exactly once, even after the heartbeat cache keys expire.
 *
 * Every transition fires an event (ext.node.offline / ext.node.recovered /
 * ext.node.load_alert / ext.node.load_recovered) with `muted` and `notified`
 * flags; only unmuted transitions outside the quiet period are sent to Telegram.
 */
class NodeAlertService
{
    private $notifier;
    private $summary;

    public function __construct(?NodeNotifier $notifier = null)
    {
        $this->notifier = $notifier ?: new NodeNotifier();
    }

    public static function offlineEnabled(): bool
    {
        return NodesSettings::on('node_alert_enable');
    }

    public static function loadEnabled(): bool
    {
        return NodesSettings::on('node_load_alert_enable');
    }

    /** @return array summary: checked, offline, recovered, load_alert, load_recovered (lists of "type:id") */
    public function run(?int $now = null): array
    {
        $now = $now ?? time();
        $this->summary = ['checked' => 0, 'offline' => [], 'recovered' => [], 'load_alert' => [], 'load_recovered' => []];
        $offline = self::offlineEnabled();
        $load = self::loadEnabled();
        if (!$offline && !$load) {
            return $this->summary;
        }

        // check:server and nodes:check may both be scheduled: never evaluate twice at the same time
        $lock = Cache::lock('EXT_NODE_ALERT_RUN', 120);
        if (!$lock->get()) {
            $this->summary['skipped'] = true;
            return $this->summary;
        }
        try {
            $this->evaluate($now, $offline, $load);
        } finally {
            $lock->release();
        }
        return $this->summary;
    }

    private function evaluate(int $now, bool $offline, bool $load): void
    {
        $nodes = NodeRegistry::all(true);
        $states = self::states();
        $samples = $load ? $this->recentSamples($now) : [];

        $seen = [];
        foreach ($nodes as $node) {
            $key = NodeRegistry::key($node['type'], $node['id']);
            $seen[$key] = true;
            $state = $states[$key] ?? new ExtNodeState([
                'server_type' => $node['type'],
                'server_id' => $node['id'],
                'status' => ExtNodeState::STATUS_UNKNOWN,
            ]);
            if ($offline) {
                $this->checkOffline($node, $state, $now);
            }
            if ($load) {
                $this->checkLoad($node, $state, $samples[$key] ?? [], $now);
            }
            if (!$state->exists || $state->isDirty()) {
                $state->save();
            }
            $this->summary['checked']++;
        }
        // forget state of deleted nodes (keep rows that only carry settings? no: the node is gone)
        foreach ($states as $key => $state) {
            if (!isset($seen[$key])) $state->delete();
        }
    }

    /** @return ExtNodeState[] keyed by "type:id" */
    public static function states(): array
    {
        $out = [];
        foreach (ExtNodeState::all() as $state) {
            $out[NodeRegistry::key($state->server_type, $state->server_id)] = $state;
        }
        return $out;
    }

    /** Last contact time per the configured basis (null = never seen). */
    public static function lastContact(string $type, int $id): ?int
    {
        $hb = NodeRegistry::heartbeat($type, $id);
        if (NodesSettings::value('node_alert_basis') === 'push') {
            return $hb['push'];
        }
        $values = array_filter([$hb['check'], $hb['push'], $hb['load']]);
        return $values ? max($values) : null;
    }

    // ------------------------------------------------------------- offline

    private function checkOffline(array $node, ExtNodeState $state, int $now): void
    {
        $contact = self::lastContact($node['type'], (int)$node['id']);
        if ($contact !== null && ($state->last_seen_at === null || $contact > $state->last_seen_at)) {
            $state->last_seen_at = $contact;
        }
        $last = $state->last_seen_at;
        if ($last === null) {
            return; // never connected: nothing to report
        }
        $threshold = max(60, NodesSettings::int('node_alert_offline_seconds'));
        $isOffline = ($now - $last) > $threshold;
        $muted = $state->isMuted($now);

        if ($isOffline && $state->status !== ExtNodeState::STATUS_OFFLINE) {
            $state->status = ExtNodeState::STATUS_OFFLINE;
            $state->status_changed_at = $now;
            $notify = !$muted && !$this->inQuietPeriod($state->offline_alert_at, $now);
            if ($notify) {
                $this->notifier->send(self::message('🔴 节点掉线', $node, [
                    '最后通讯：' . self::fmtTime($last) . '（' . self::fmtDuration($now - $last) . '前）',
                ]));
                $state->offline_alert_at = $now;
            }
            $state->offline_notified = $notify ? 1 : 0;
            $this->summary['offline'][] = NodeRegistry::key($node['type'], $node['id']);
            Event::dispatch('ext.node.offline', [self::payload($node, $last, $muted, $notify)]);
        } elseif (!$isOffline && $state->status === ExtNodeState::STATUS_OFFLINE) {
            $since = $state->status_changed_at;
            $notify = $state->offline_notified && !$muted && NodesSettings::on('node_alert_notify_recovery');
            if ($notify) {
                $lines = [];
                if ($since) $lines[] = '掉线时长：约 ' . self::fmtDuration($now - $since);
                $this->notifier->send(self::message('🟢 节点恢复', $node, $lines));
            }
            $state->status = ExtNodeState::STATUS_ONLINE;
            $state->status_changed_at = $now;
            $state->offline_notified = 0;
            $this->summary['recovered'][] = NodeRegistry::key($node['type'], $node['id']);
            Event::dispatch('ext.node.recovered', [self::payload($node, $last, $muted, $notify)]);
        } elseif (!$isOffline && $state->status === ExtNodeState::STATUS_UNKNOWN) {
            $state->status = ExtNodeState::STATUS_ONLINE;
            $state->status_changed_at = $now;
        }
    }

    // ---------------------------------------------------------------- load

    /** Samples of the alert window for every node, keyed by "type:id", oldest first. */
    private function recentSamples(int $now): array
    {
        $window = $this->window();
        $interval = $this->interval();
        $since = $now - max($window, 0) - $interval * 2;
        $out = [];
        $rows = ExtNodeLoad::where('recorded_at', '>=', $since)->orderBy('recorded_at')->get();
        foreach ($rows as $row) {
            $out[NodeRegistry::key($row->server_type, $row->server_id)][] = NodeLoadService::withPercent($row->toArray());
        }
        return $out;
    }

    private function window(): int
    {
        return max(0, NodesSettings::int('node_load_alert_minutes')) * 60;
    }

    private function interval(): int
    {
        return max(10, NodesSettings::int('node_load_sample_seconds'));
    }

    /** Effective thresholds (percent, 0 = off) for a node. */
    public static function thresholds(?ExtNodeState $state): array
    {
        $pick = function ($field, $global) use ($state) {
            $own = $state ? $state->{$field} : null;
            return $own !== null ? (int)$own : NodesSettings::int($global);
        };
        return [
            'cpu' => $pick('cpu_threshold', 'node_load_cpu_threshold'),
            'mem' => $pick('mem_threshold', 'node_load_mem_threshold'),
            'disk' => $pick('disk_threshold', 'node_load_disk_threshold'),
        ];
    }

    private function checkLoad(array $node, ExtNodeState $state, array $samples, int $now): void
    {
        $interval = $this->interval();
        $window = $this->window();
        $latest = $samples ? $samples[count($samples) - 1] : null;
        $current = NodeLoadService::current($node['type'], $node['id']);
        if ($current && (!$latest || $current['recorded_at'] >= $latest['recorded_at'])) {
            $latest = $current;
        }
        // stale data (node stopped reporting) neither raises nor clears an alert
        if (!$latest || $latest['recorded_at'] < $now - $interval * 2 - 60) {
            return;
        }
        $fields = ['cpu' => 'cpu', 'mem' => 'mem_percent', 'disk' => 'disk_percent'];
        $labels = ['cpu' => 'CPU', 'mem' => '内存', 'disk' => '磁盘'];
        $thresholds = self::thresholds($state);
        $inWindow = array_values(array_filter($samples, function ($s) use ($now, $window) {
            return $s['recorded_at'] >= $now - $window;
        }));
        $covered = $window === 0 || ($inWindow && $inWindow[0]['recorded_at'] <= $now - $window + (int)($interval * 1.5));

        $reasons = [];
        $allBelow = true;
        foreach ($fields as $metric => $field) {
            $limit = $thresholds[$metric];
            if ($limit <= 0) continue;
            $value = $latest[$field] ?? null;
            if ($value === null) continue;
            if ($value >= $limit) $allBelow = false;
            if ($window === 0) {
                $over = $value >= $limit;
            } else {
                $over = $covered && $value >= $limit;
                foreach ($inWindow as $s) {
                    if (!isset($s[$field]) || $s[$field] === null || $s[$field] < $limit) {
                        $over = false;
                        break;
                    }
                }
            }
            if ($over) {
                $reasons[] = sprintf('%s %s%%（阈值 %d%%）', $labels[$metric], rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.'), $limit);
            }
        }
        $muted = $state->isMuted($now);
        $key = NodeRegistry::key($node['type'], $node['id']);

        if ($reasons && !$state->load_status) {
            $notify = !$muted && !$this->inQuietPeriod($state->load_alert_at, $now);
            $reason = implode('，', $reasons);
            if ($notify) {
                $lines = ['负载：' . $reason];
                if ($window > 0) $lines[] = '持续：超过 ' . intdiv($window, 60) . ' 分钟';
                $this->notifier->send(self::message('🟠 节点负载过高', $node, $lines));
                $state->load_alert_at = $now;
            }
            $state->load_status = 1;
            $state->load_reason = mb_substr($reason, 0, 255);
            $state->load_notified = $notify ? 1 : 0;
            $this->summary['load_alert'][] = $key;
            Event::dispatch('ext.node.load_alert', [array_merge(self::payload($node, $latest['recorded_at'], $muted, $notify), ['reasons' => $reasons])]);
        } elseif ($state->load_status && $allBelow) {
            $notify = $state->load_notified && !$muted && NodesSettings::on('node_alert_notify_recovery');
            if ($notify) {
                $this->notifier->send(self::message('🟢 节点负载恢复', $node, [
                    sprintf('当前：CPU %s%%，内存 %s%%', $latest['cpu'] ?? '-', $latest['mem_percent'] ?? '-'),
                ]));
            }
            $state->load_status = 0;
            $state->load_reason = null;
            $state->load_notified = 0;
            $this->summary['load_recovered'][] = $key;
            Event::dispatch('ext.node.load_recovered', [self::payload($node, $latest['recorded_at'], $muted, $notify)]);
        }
    }

    // ------------------------------------------------------------- helpers

    private function inQuietPeriod(?int $lastAlertAt, int $now): bool
    {
        $quiet = max(0, NodesSettings::int('node_alert_quiet_minutes')) * 60;
        return $quiet > 0 && $lastAlertAt !== null && ($now - $lastAlertAt) < $quiet;
    }

    private static function payload(array $node, ?int $lastCheckAt, bool $muted, bool $notified): array
    {
        return [
            'server_id' => (int)$node['id'],
            'type' => $node['type'],
            'name' => $node['name'],
            'last_check_at' => $lastCheckAt,
            'muted' => $muted,
            'notified' => $notified,
        ];
    }

    /** Plain text that is also safe for the admin job's Markdown parse mode. */
    public static function message(string $title, array $node, array $lines): string
    {
        $clean = function ($s) {
            return str_replace(['*', '`', '[', ']'], '', (string)$s);
        };
        $out = [$title, '----', '节点名称：' . $clean($node['name']) . '（' . $node['type'] . ' #' . $node['id'] . '）'];
        if (!empty($node['host'])) $out[] = '节点地址：' . $clean($node['host']);
        foreach ($lines as $line) $out[] = $clean($line);
        $out[] = '时间：' . self::fmtTime(time());
        return implode("\n", $out);
    }

    public static function fmtTime(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    public static function fmtDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) return $seconds . ' 秒';
        if ($seconds < 3600) return intdiv($seconds, 60) . ' 分钟';
        if ($seconds < 86400) return intdiv($seconds, 3600) . ' 小时 ' . intdiv($seconds % 3600, 60) . ' 分钟';
        return intdiv($seconds, 86400) . ' 天 ' . intdiv($seconds % 86400, 3600) . ' 小时';
    }
}
