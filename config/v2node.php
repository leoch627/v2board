<?php

/*
 * v2node 一键部署和 Audit 下发的设置，写在 .env 里，改完执行 php artisan config:cache。
 * 全部留空时：安装命令不带 --audit-token，Audit 不下发。说明见 docs/v2node-deploy.md。
 */
return [
    // off = 恢复上游原来的安装命令
    'deploy_source' => env('V2NODE_DEPLOY_SOURCE'),
    // 节点访问面板的地址，留空用系统配置里的「服务端 API 地址」或站点地址
    'api_host' => env('V2NODE_API_HOST'),

    // off = 不下发（节点沿用本地配置），on = 下发，force_off = 强制关闭所有节点的 Audit
    'audit_mode' => env('V2NODE_AUDIT_MODE', 'off'),
    'audit_endpoint' => env('V2NODE_AUDIT_ENDPOINT') ?: 'https://analyze.starrails.de/api/ingest/node',
    // 填了就写进安装命令；是否由面板下发到所有节点只看上面的 audit_mode
    'audit_token' => env('V2NODE_AUDIT_TOKEN'),
    'audit_interval' => env('V2NODE_AUDIT_INTERVAL', 60),
    'audit_max_dests' => env('V2NODE_AUDIT_MAX_DESTS', 50),
];
