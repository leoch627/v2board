<?php

/*
 * 按套餐限制同时在线（按来源网段计算），写在 .env 里。说明见 docs/online-limit.md。
 */
$mode = strtolower(trim((string)env('ONLINE_LIMIT_MODE', 'off')));

$plans = [];
foreach (explode(',', (string)env('ONLINE_LIMIT_PLANS', '')) as $item) {
    // 套餐 ID:上限，例如 4:3,5:5
    if (preg_match('/^\s*(\d+)\s*:\s*(\d+)\s*$/', $item, $m) && (int)$m[2] > 0) {
        $plans[(int)$m[1]] = (int)$m[2];
    }
}

return [
    // off = 关闭，record = 仅记录，enforce = 下发给节点拦截；其他值一律当作 off
    'mode' => in_array($mode, ['record', 'enforce'], true) ? $mode : 'off',
    'plans' => $plans,
    // 连续超限多少秒才算超
    'after' => max(60, (int)env('ONLINE_LIMIT_AFTER', 600)),
    // 同一时刻有这么多个用户共用的 IP 当作没开 PROXY protocol 的中转，不计
    'shared_users' => 5,
    // 不计的 IP 或网段
    'ignore' => array_values(array_filter(array_map('trim', explode(',', (string)env('ONLINE_LIMIT_IGNORE', ''))))),
];
