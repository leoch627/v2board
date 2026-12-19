<?php

namespace App\Ext\Nodes;

use App\Models\ServerGroup;
use App\Models\ServerRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bulk edit, export and import of nodes across all node tables.
 */
class NodeTransfer
{
    const FORMAT = 'v2board-nodes';
    const VERSION = 1;
    const MAX_IMPORT = 500;
    const MAX_BULK = 1000;

    /** Where the TLS fields live per type: [tls flag column, sni path, insecure path]; null = not supported. */
    const TLS_MAP = [
        'vmess' => ['tls', 'tlsSettings.serverName', 'tlsSettings.allowInsecure'],
        'vless' => ['tls', 'tls_settings.server_name', 'tls_settings.allow_insecure'],
        'v2node' => ['tls', 'tls_settings.server_name', 'tls_settings.allow_insecure'],
        'trojan' => [null, 'server_name', 'allow_insecure'],
        'tuic' => [null, 'server_name', 'insecure'],
        'hysteria' => [null, 'server_name', 'insecure'],
        'anytls' => [null, 'server_name', 'insecure'],
        'shadowsocks' => [null, null, null],
    ];

    // ----------------------------------------------------------- bulk edit

    /**
     * @param array $refs   [[type, id], ...]
     * @param array $changes keys (all optional): group_mode set|add|remove + group_ids[],
     *        rate, show, tags_mode set|add|remove + tags[], tls (0|1), server_name ('' clears), insecure (0|1)
     */
    public static function bulkUpdate(array $refs, array $changes): array
    {
        if (!$refs) {
            throw ValidationException::withMessages(['nodes' => '请选择节点']);
        }
        if (count($refs) > self::MAX_BULK) {
            throw ValidationException::withMessages(['nodes' => '一次最多修改 ' . self::MAX_BULK . ' 个节点']);
        }
        $changes = self::validateChanges($changes);
        if (!$changes) {
            throw ValidationException::withMessages(['changes' => '没有要修改的内容']);
        }
        $updated = [];
        $skipped = [];
        $missing = [];
        DB::transaction(function () use ($refs, $changes, &$updated, &$skipped, &$missing) {
            foreach ($refs as [$type, $id]) {
                $key = NodeRegistry::key($type, $id);
                $class = NodeRegistry::model($type);
                $node = $class::lockForUpdate()->find($id);
                if (!$node) {
                    $missing[] = $key;
                    continue;
                }
                $notes = self::applyChanges($type, $node, $changes);
                if ($notes) $skipped[] = ['node' => $key, 'name' => $node->name, 'fields' => $notes];
                if ($node->isDirty()) {
                    $node->save();
                    $updated[] = $key;
                }
            }
        });
        return ['updated' => count($updated), 'updated_nodes' => $updated, 'skipped' => $skipped, 'not_found' => $missing];
    }

    private static function validateChanges(array $input): array
    {
        $data = array_filter($input, function ($v) {
            return $v !== null;
        });
        validator($data, [
            'group_mode' => 'nullable|in:set,add,remove',
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'integer',
            'rate' => 'nullable|numeric|min:0|max:1000000',
            'show' => 'nullable|in:0,1',
            'tags_mode' => 'nullable|in:set,add,remove',
            'tags' => 'nullable|array',
            'tags.*' => 'string|max:64',
            'tls' => 'nullable|in:0,1',
            'server_name' => 'nullable|string|max:255',
            'insecure' => 'nullable|in:0,1',
        ], [
            'tls.in' => '批量修改仅支持关闭(0)或开启(1) TLS，Reality 请在节点编辑中设置',
        ])->validate();
        $out = [];
        if (!empty($data['group_mode'])) {
            $ids = array_values(array_unique(array_map('intval', $data['group_ids'] ?? [])));
            if ($data['group_mode'] === 'set' && !$ids) {
                throw ValidationException::withMessages(['group_ids' => '请选择权限组']);
            }
            $unknown = array_diff($ids, ServerGroup::whereIn('id', $ids)->pluck('id')->map('intval')->all());
            if ($unknown) {
                throw ValidationException::withMessages(['group_ids' => '权限组不存在：' . implode(',', $unknown)]);
            }
            $out['group'] = [$data['group_mode'], $ids];
        }
        if (isset($data['rate']) && $data['rate'] !== '') $out['rate'] = (string)($data['rate'] + 0);
        if (isset($data['show']) && $data['show'] !== '') $out['show'] = (int)$data['show'];
        if (!empty($data['tags_mode'])) {
            $tags = array_values(array_unique(array_filter(array_map('trim', $data['tags'] ?? []), 'strlen')));
            $out['tags'] = [$data['tags_mode'], $tags];
        }
        if (isset($data['tls']) && $data['tls'] !== '') $out['tls'] = (int)$data['tls'];
        if (array_key_exists('server_name', $input)) $out['server_name'] = trim((string)$input['server_name']) === '' ? null : trim((string)$input['server_name']);
        if (isset($data['insecure']) && $data['insecure'] !== '') $out['insecure'] = (int)$data['insecure'];
        return $out;
    }

    /** @return array fields that do not apply to this node type */
    private static function applyChanges(string $type, $node, array $changes): array
    {
        $notes = [];
        if (isset($changes['group'])) {
            [$mode, $ids] = $changes['group'];
            $ids = array_map('strval', $ids);
            $current = array_map('strval', (array)($node->group_id ?? []));
            if ($mode === 'set') $next = $ids;
            elseif ($mode === 'add') $next = array_values(array_unique(array_merge($current, $ids)));
            else $next = array_values(array_diff($current, $ids));
            if (!$next) {
                $notes[] = 'group_id（移除后为空，未修改）';
            } elseif ($next !== $current) {
                $node->group_id = $next;
            }
        }
        if (isset($changes['rate'])) $node->rate = $changes['rate'];
        if (isset($changes['show'])) $node->show = $changes['show'];
        if (isset($changes['tags'])) {
            [$mode, $tags] = $changes['tags'];
            $current = array_values((array)($node->tags ?? []));
            if ($mode === 'set') $next = $tags;
            elseif ($mode === 'add') $next = array_values(array_unique(array_merge($current, $tags)));
            else $next = array_values(array_diff($current, $tags));
            if ($next !== $current) $node->tags = $next ?: null;
        }
        [$tlsCol, $sniPath, $insecurePath] = self::TLS_MAP[$type];
        if (array_key_exists('tls', $changes)) {
            if ($tlsCol) $node->{$tlsCol} = $changes['tls'];
            else $notes[] = 'tls';
        }
        if (array_key_exists('server_name', $changes)) {
            if ($sniPath) self::setPath($node, $sniPath, $changes['server_name']);
            else $notes[] = 'server_name';
        }
        if (array_key_exists('insecure', $changes)) {
            if ($insecurePath) self::setPath($node, $insecurePath, $changes['insecure']);
            else $notes[] = 'insecure';
        }
        return $notes;
    }

    private static function setPath($node, string $path, $value): void
    {
        if (strpos($path, '.') === false) {
            $node->{$path} = $value;
            return;
        }
        [$column, $key] = explode('.', $path, 2);
        $settings = $node->{$column};
        if (!is_array($settings)) $settings = [];
        if ($value === null) unset($settings[$key]);
        else $settings[$key] = $value;
        $node->{$column} = $settings ?: null;
    }

    // -------------------------------------------------------------- export

    /** @param array|null $refs null = every node */
    public static function export(?array $refs): array
    {
        $nodes = [];
        if ($refs === null) {
            foreach (NodeRegistry::TYPES as $type => $class) {
                foreach ($class::orderBy('id')->get() as $model) {
                    $nodes[] = self::exportRow($type, $model);
                }
            }
        } else {
            foreach ($refs as [$type, $id]) {
                $model = NodeRegistry::find($type, $id);
                if ($model) $nodes[] = self::exportRow($type, $model);
            }
        }
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => time(),
            'count' => count($nodes),
            'nodes' => $nodes,
        ];
    }

    private static function exportRow(string $type, $model): array
    {
        $row = $model->attributesToArray();
        $ref = (int)$row['id'];
        unset($row['id']);
        return array_merge(['type' => $type, '_ref' => $ref], $row);
    }

    // -------------------------------------------------------------- import

    /**
     * Create new nodes from an export. All-or-nothing.
     * @param string|array $payload JSON text or decoded data
     */
    public static function import($payload): array
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages(['payload' => '不是合法的 JSON：' . json_last_error_msg()]);
            }
            $payload = $decoded;
        }
        if (!is_array($payload)) {
            throw ValidationException::withMessages(['payload' => '导入内容为空']);
        }
        if (isset($payload['format']) && $payload['format'] !== self::FORMAT) {
            throw ValidationException::withMessages(['payload' => '不支持的文件格式：' . (is_string($payload['format']) ? $payload['format'] : '?')]);
        }
        $items = array_key_exists('nodes', $payload) ? $payload['nodes'] : $payload;
        if (!is_array($items) || !$items || array_keys($items) !== range(0, count($items) - 1)) {
            throw ValidationException::withMessages(['payload' => '未找到节点列表（nodes）']);
        }
        if (count($items) > self::MAX_IMPORT) {
            throw ValidationException::withMessages(['payload' => '一次最多导入 ' . self::MAX_IMPORT . ' 个节点']);
        }

        $groupIds = ServerGroup::pluck('id')->map('intval')->all();
        $routeIds = ServerRoute::pluck('id')->map('intval')->all();
        $columns = [];
        $errors = [];
        $warnings = [];
        $prepared = [];
        foreach ($items as $index => $item) {
            $label = '第 ' . ($index + 1) . ' 个节点';
            if (!is_array($item)) {
                $errors[] = $label . '：格式错误';
                continue;
            }
            $type = NodeRegistry::normalize($item['type'] ?? '');
            if (!$type) {
                $errors[] = $label . '：未知的节点类型 ' . (is_scalar($item['type'] ?? null) ? $item['type'] : '');
                continue;
            }
            $label .= '（' . $type . (isset($item['name']) && is_scalar($item['name']) ? ' ' . $item['name'] : '') . '）';
            $columns[$type] = $columns[$type] ?? self::columns($type);
            [$attrs, $itemErrors, $unknown] = self::prepare($type, $item, $columns[$type], $groupIds, $routeIds);
            foreach ($itemErrors as $e) $errors[] = $label . '：' . $e;
            foreach ($unknown as $u) $warnings['unknown:' . $type . '.' . $u] = '已忽略未知字段 ' . $type . '.' . $u;
            $prepared[] = [
                'index' => $index,
                'type' => $type,
                'ref' => isset($item['_ref']) && is_numeric($item['_ref']) ? (int)$item['_ref'] : null,
                'attrs' => $attrs,
                'label' => $label,
            ];
        }
        if ($errors) {
            throw ValidationException::withMessages(['payload' => array_slice($errors, 0, 50)]);
        }

        $refs = [];
        foreach ($prepared as $p) {
            if ($p['ref'] !== null) $refs[$p['type'] . ':' . $p['ref']] = true;
        }
        // parents first, so children can point at the new ids
        usort($prepared, function ($a, $b) use ($refs) {
            $ca = self::parentInFile($a, $refs) ? 1 : 0;
            $cb = self::parentInFile($b, $refs) ? 1 : 0;
            return [$ca, $a['index']] <=> [$cb, $b['index']];
        });
        $created = [];
        DB::transaction(function () use ($prepared, $refs, &$created, &$warnings) {
            $map = [];
            foreach ($prepared as $p) {
                $attrs = $p['attrs'];
                $parent = $attrs['parent_id'] ?? null;
                if ($parent) {
                    $refKey = $p['type'] . ':' . $parent;
                    if (isset($refs[$refKey])) {
                        $attrs['parent_id'] = $map[$refKey] ?? null;
                    } else {
                        $local = NodeRegistry::find($p['type'], $parent);
                        if (!$local || $local->parent_id) {
                            $attrs['parent_id'] = null;
                            $warnings[] = $p['label'] . '：父节点 #' . $parent . ' 不存在，已导入为独立节点';
                        }
                    }
                }
                $class = NodeRegistry::model($p['type']);
                $model = new $class();
                foreach ($attrs as $k => $v) $model->{$k} = $v;
                $model->save();
                if ($p['ref'] !== null) $map[$p['type'] . ':' . $p['ref']] = $model->id;
                $created[] = ['type' => $p['type'], 'id' => (int)$model->id, 'name' => $model->name, 'index' => $p['index']];
            }
        });
        usort($created, function ($a, $b) {
            return $a['index'] <=> $b['index'];
        });
        return [
            'created' => count($created),
            'nodes' => array_map(function ($c) {
                unset($c['index']);
                return $c;
            }, $created),
            'warnings' => array_values($warnings),
        ];
    }

    private static function parentInFile(array $p, array $refs): bool
    {
        $parent = $p['attrs']['parent_id'] ?? null;
        return $parent && isset($refs[$p['type'] . ':' . $parent]);
    }

    /** Column info of a node table: name => [nullable, has_default]. */
    private static function columns(string $type): array
    {
        $class = NodeRegistry::model($type);
        $table = (new $class())->getTable();
        $out = [];
        foreach (DB::select('SHOW COLUMNS FROM `' . $table . '`') as $col) {
            $col = (array)$col;
            $out[$col['Field']] = [
                'nullable' => $col['Null'] === 'YES',
                'default' => $col['Default'] !== null,
                'auto' => stripos($col['Extra'] ?? '', 'auto_increment') !== false,
                'type' => strtolower($col['Type']),
            ];
        }
        return $out;
    }

    /** @return array [attributes, errors, unknown keys] */
    private static function prepare(string $type, array $item, array $columns, array $groupIds, array $routeIds): array
    {
        $class = NodeRegistry::model($type);
        $casts = (new $class())->getCasts();
        $errors = [];
        $unknown = [];
        $attrs = [];
        foreach ($item as $key => $value) {
            if (in_array($key, ['type', '_ref', 'id', 'updated_at'], true)) continue;
            if (!isset($columns[$key])) {
                $unknown[] = $key;
                continue;
            }
            if (($casts[$key] ?? null) === 'array') {
                if (is_string($value) && trim($value) !== '') {
                    $decoded = json_decode($value, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $errors[] = $key . ' 不是合法的 JSON';
                        continue;
                    }
                    $value = $decoded;
                } elseif ($value === '') {
                    $value = null;
                }
                if ($value !== null && !is_array($value)) {
                    $errors[] = $key . ' 必须是数组/对象';
                    continue;
                }
            } elseif (is_array($value)) {
                $errors[] = $key . ' 不能是数组';
                continue;
            } elseif (is_bool($value)) {
                $value = (int)$value;
            }
            $attrs[$key] = $value;
        }
        foreach ($columns as $name => $col) {
            if ($col['auto'] || in_array($name, ['created_at', 'updated_at'], true)) continue;
            if (!$col['nullable'] && !$col['default'] && (!array_key_exists($name, $attrs) || $attrs[$name] === null || $attrs[$name] === '')) {
                $errors[] = '缺少字段 ' . $name;
            }
            if (!$col['nullable'] && $col['default'] && array_key_exists($name, $attrs) && $attrs[$name] === null) {
                unset($attrs[$name]); // fall back to the column default
            }
        }

        $rules = [
            'name' => 'required|string|max:255',
            'host' => 'required|string|max:255',
            'port' => ['required', 'regex:/^\d{1,5}(-\d{1,5})?$/'],
            'server_port' => 'required|integer|min:1|max:65535',
            'rate' => 'required|numeric|min:0',
            'show' => 'nullable|in:0,1',
            'sort' => 'nullable|integer',
            'parent_id' => 'nullable|integer|min:1',
            'group_id' => 'required|array|min:1',
            'route_id' => 'nullable|array',
            'tags' => 'nullable|array',
            'created_at' => 'nullable|integer|min:1',
        ];
        if (in_array($type, ['vless', 'v2node'], true)) $rules['tls'] = 'required|in:0,1,2';
        if ($type === 'vmess') $rules['tls'] = 'nullable|in:0,1';
        if ($type === 'hysteria') $rules['version'] = 'required|in:1,2';
        if ($type === 'v2node') $rules['protocol'] = 'required|in:shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls';
        $validator = validator($attrs, $rules);
        foreach ($validator->errors()->all() as $message) {
            $errors[] = $message;
        }
        if (!empty($attrs['group_id']) && is_array($attrs['group_id'])) {
            $ids = array_map('intval', $attrs['group_id']);
            $bad = array_diff($ids, $groupIds);
            if ($bad) $errors[] = '权限组不存在：' . implode(',', $bad);
            $attrs['group_id'] = array_map('strval', $ids);
        }
        if (!empty($attrs['route_id']) && is_array($attrs['route_id'])) {
            $ids = array_map('intval', $attrs['route_id']);
            $bad = array_diff($ids, $routeIds);
            if ($bad) $errors[] = '路由不存在：' . implode(',', $bad);
            $attrs['route_id'] = array_map('strval', $ids);
        }
        if (isset($attrs['created_at']) && !(is_numeric($attrs['created_at']) && (int)$attrs['created_at'] > 0)) {
            unset($attrs['created_at']);
        }
        return [$attrs, array_values(array_unique($errors)), $unknown];
    }
}
