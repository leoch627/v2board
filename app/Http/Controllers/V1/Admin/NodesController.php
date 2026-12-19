<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Nodes\NodeAlertService;
use App\Ext\Nodes\NodeLoadService;
use App\Ext\Nodes\NodeRegistry;
use App\Ext\Nodes\NodeTransfer;
use App\Ext\Nodes\UserNodeTraffic;
use App\Ext\Settings\NodesSettings;
use App\Http\Controllers\Controller;
use App\Models\ExtNodeState;
use App\Models\StatServer;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Area "nodes" (admin): monitoring dashboard, alert settings per node,
 * per-user per-node traffic, bulk edit and import/export.
 */
class NodesController extends Controller
{
    /** All nodes with heartbeat, live status, alert state and current load. */
    public function overview(Request $request)
    {
        $now = time();
        $threshold = max(60, NodesSettings::int('node_alert_offline_seconds'));
        $states = NodeAlertService::states();
        $rows = [];
        foreach (NodeRegistry::all() as $node) {
            $heartbeatId = $node['parent_id'] ?: $node['id'];
            $stateKey = NodeRegistry::key($node['type'], $heartbeatId);
            $state = $states[$stateKey] ?? null;
            $hb = NodeRegistry::heartbeat($node['type'], $heartbeatId);
            $contact = NodeAlertService::lastContact($node['type'], (int)$heartbeatId);
            if ($contact === null && $state) $contact = $state->last_seen_at;
            $own = $state && !$node['parent_id'] ? $state : null;
            $rows[] = [
                'type' => $node['type'],
                'id' => (int)$node['id'],
                'name' => $node['name'],
                'host' => $node['host'],
                'parent_id' => $node['parent_id'] ? (int)$node['parent_id'] : null,
                'show' => (int)$node['show'],
                'rate' => $node['rate'],
                'tags' => $node['tags'] ?: [],
                'group_id' => $node['group_id'] ?: [],
                'heartbeat' => $hb,
                'last_contact' => $contact,
                'online' => $contact === null ? null : ($now - $contact) <= $threshold,
                'alert_status' => $state ? $state->status : ExtNodeState::STATUS_UNKNOWN,
                'status_changed_at' => $state ? $state->status_changed_at : null,
                'muted' => $own ? $own->isMuted($now) : false,
                'mute_until' => $own && $own->isMuted($now) ? $own->mute_until : null,
                'thresholds' => [
                    'cpu' => $own ? $own->cpu_threshold : null,
                    'mem' => $own ? $own->mem_threshold : null,
                    'disk' => $own ? $own->disk_threshold : null,
                ],
                'effective_thresholds' => NodeAlertService::thresholds($own),
                'load_status' => $state ? $state->load_status : 0,
                'load_reason' => $state ? $state->load_reason : null,
                'load' => NodeLoadService::current($node['type'], $heartbeatId),
            ];
        }
        return response(['data' => [
            'nodes' => $rows,
            'now' => $now,
            'offline_seconds' => $threshold,
            'alert_enable' => NodeAlertService::offlineEnabled(),
            'load_alert_enable' => NodeAlertService::loadEnabled(),
        ]]);
    }

    /** Load series of one node. */
    public function load(Request $request)
    {
        [$type, $id] = $this->node($request);
        $hours = (int)($request->validate(['hours' => 'nullable|integer|min:1|max:720'])['hours'] ?? 24);
        $to = time();
        $from = $to - $hours * 3600;
        return response(['data' => [
            'from' => $from,
            'to' => $to,
            'series' => NodeLoadService::series($type, $id, $from, $to, 240),
            'current' => NodeLoadService::current($type, $id),
            'thresholds' => NodeAlertService::thresholds(ExtNodeState::where('server_type', $type)->where('server_id', $id)->first()),
        ]]);
    }

    /** Daily traffic of one node from v2_stat_server. */
    public function traffic(Request $request)
    {
        [$type, $id] = $this->node($request);
        $days = (int)($request->validate(['days' => 'nullable|integer|min:1|max:366'])['days'] ?? 30);
        $since = strtotime(date('Y-m-d')) - ($days - 1) * 86400;
        $rows = StatServer::where('server_type', $type)
            ->where('server_id', $id)
            ->where('record_at', '>=', $since)
            ->orderBy('record_at')
            ->get(['record_at', 'u', 'd'])
            ->map(function ($r) {
                return ['date' => date('Y-m-d', $r->record_at), 'record_at' => (int)$r->record_at, 'u' => (int)$r->u, 'd' => (int)$r->d];
            });
        return response(['data' => $rows]);
    }

    /** Top users of one node for a date range. */
    public function topUsers(Request $request)
    {
        [$type, $id] = $this->node($request);
        [, $start, $end] = UserNodeTraffic::range($request->only(['start', 'end']));
        return response(['data' => UserNodeTraffic::topUsers($type, $id, $start, $end, 50)]);
    }

    /** Mute / unmute alerts of a node: muted=1 [minutes=N] or muted=0. */
    public function mute(Request $request)
    {
        [$type, $id] = $this->node($request, true);
        $params = $request->validate([
            'muted' => 'required|in:0,1',
            'minutes' => 'nullable|integer|min:1|max:525600',
        ]);
        $state = $this->state($type, $id);
        $state->muted = (int)$params['muted'];
        $state->mute_until = $state->muted && !empty($params['minutes']) ? time() + (int)$params['minutes'] * 60 : null;
        $state->save();
        return response(['data' => true]);
    }

    /** Per-node load thresholds (percent); empty = use the global setting, 0 = off. */
    public function thresholds(Request $request)
    {
        [$type, $id] = $this->node($request, true);
        $params = $request->validate([
            'cpu' => 'nullable|integer|min:0|max:100',
            'mem' => 'nullable|integer|min:0|max:100',
            'disk' => 'nullable|integer|min:0|max:100',
        ]);
        $state = $this->state($type, $id);
        foreach (['cpu', 'mem', 'disk'] as $metric) {
            $value = $params[$metric] ?? null;
            $state->{$metric . '_threshold'} = $value === null || $value === '' ? null : (int)$value;
        }
        $state->save();
        return response(['data' => NodeAlertService::thresholds($state)]);
    }

    /** Run the alert check now. */
    public function check(Request $request)
    {
        if (!NodeAlertService::offlineEnabled() && !NodeAlertService::loadEnabled()) {
            abort(500, '节点告警未启用，请先在扩展设置中开启');
        }
        return response(['data' => (new NodeAlertService())->run()]);
    }

    /** Traffic of one user by node (user_id or email). */
    public function userTraffic(Request $request)
    {
        $params = $request->validate([
            'user_id' => 'nullable|integer|min:1',
            'email' => 'nullable|string|max:255',
        ]);
        $user = null;
        if (!empty($params['user_id'])) {
            $user = User::find($params['user_id']);
        } elseif (!empty($params['email'])) {
            $user = User::where('email', $params['email'])->first();
        }
        if (!$user) {
            abort(500, '用户不存在');
        }
        [$period, $start, $end] = UserNodeTraffic::range($request->only(['period', 'start', 'end']));
        $data = UserNodeTraffic::forUser($user->id, $period, $start, $end);
        $data['user'] = ['id' => $user->id, 'email' => $user->email];
        return response(['data' => $data]);
    }

    public function bulkUpdate(Request $request)
    {
        $refs = NodeRegistry::parseRefs($request->input('nodes', []));
        $changes = $request->only(['group_mode', 'group_ids', 'rate', 'show', 'tags_mode', 'tags', 'tls', 'server_name', 'insecure']);
        return response(['data' => NodeTransfer::bulkUpdate($refs, $changes)]);
    }

    /** nodes[]=type:id (or all=1); returns a JSON file. */
    public function export(Request $request)
    {
        $refs = $request->input('all') ? null : NodeRegistry::parseRefs($request->input('nodes', []));
        if ($refs !== null && !$refs) {
            abort(500, '请选择节点');
        }
        $data = NodeTransfer::export($refs);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return response($json, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="nodes-' . date('Ymd-His') . '.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * secret_payload = exported JSON text (or upload "file"). The field name makes the
     * audit log mask it: exports contain node secrets (Reality private keys, obfs passwords).
     */
    public function import(Request $request)
    {
        $payload = $request->input('secret_payload');
        if ($payload === null && $request->hasFile('file')) {
            $file = $request->file('file');
            if ($file->getSize() > 5 * 1024 * 1024) abort(500, '文件过大');
            $payload = file_get_contents($file->getRealPath());
        }
        if (!is_string($payload) || trim($payload) === '') {
            abort(500, '请提供导入内容');
        }
        if (strlen($payload) > 5 * 1024 * 1024) {
            abort(500, '导入内容过大');
        }
        return response(['data' => NodeTransfer::import($payload)]);
    }

    // ------------------------------------------------------------- helpers

    private function node(Request $request, bool $parentOnly = false): array
    {
        $request->validate([
            'type' => 'required|string',
            'id' => 'required|integer|min:1',
        ]);
        $type = NodeRegistry::normalize($request->input('type'));
        if (!$type) abort(500, '未知的节点类型');
        $node = NodeRegistry::find($type, $request->input('id'));
        if (!$node) abort(500, '节点不存在');
        if ($node->parent_id) {
            if ($parentOnly) abort(500, '子节点跟随父节点，请在父节点上设置');
            // child nodes have no backend of their own: load, traffic and heartbeat are the parent's
            return [$type, (int)$node->parent_id];
        }
        return [$type, (int)$node->id];
    }

    private function state(string $type, int $id): ExtNodeState
    {
        return ExtNodeState::firstOrNew(['server_type' => $type, 'server_id' => $id], ['status' => ExtNodeState::STATUS_UNKNOWN]);
    }
}
