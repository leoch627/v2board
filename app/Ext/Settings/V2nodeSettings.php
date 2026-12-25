<?php

namespace App\Ext\Settings;

/**
 * v2node 部署与审计（area: v2node）：
 * 一键部署命令用的脚本地址 / 对接地址，以及随节点配置下发给 v2node 的 Audit 上报配置。
 */
class V2nodeSettings
{
    const DEFAULT_SCRIPT_URL = 'https://raw.githubusercontent.com/leoch627/v2node/main/script/deploy.sh';
    const DEFAULT_AUDIT_ENDPOINT = 'https://analyze.starrails.de/api/ingest/node';

    const DEFAULTS = [
        'v2node_deploy_script_url' => self::DEFAULT_SCRIPT_URL,
        'v2node_api_host' => null,
        'v2node_deploy_source' => 'panel',
        'v2node_gh_proxy' => null,
        'v2node_audit_mode' => 'off',
        'v2node_audit_endpoint' => self::DEFAULT_AUDIT_ENDPOINT,
        'v2node_audit_token' => null,
        'v2node_audit_interval' => 60,
        'v2node_audit_max_dests' => 50,
    ];

    public static function definitions(): array
    {
        $d = self::DEFAULTS;
        return [
            'group' => 'v2node',
            'title' => 'v2node 部署与审计',
            'order' => 72,
            'fields' => [
                'v2node_api_host' => [
                    'label' => '节点对接地址',
                    'type' => 'text',
                    'rules' => ['regex:/^https?:\/\/[^\s\'"]+$/'],
                    'placeholder' => 'https://panel.example.com',
                    'help' => '节点访问面板用的地址，写进一键部署命令的 --api-host。留空时依次使用系统配置里的「服务端 API 地址」和站点地址。',
                ],
                'v2node_deploy_script_url' => [
                    'label' => '部署脚本地址',
                    'type' => 'text',
                    'default' => $d['v2node_deploy_script_url'],
                    'rules' => ['regex:/^https:\/\/[^\s\'"]+$/'],
                    'help' => 'leoch627/v2node 的一键部署脚本（install / upgrade / rollback）。',
                ],
                'v2node_deploy_source' => [
                    'label' => '安装文件来源',
                    'type' => 'select',
                    'options' => [
                        'panel' => '面板提供（失败时再连 GitHub）',
                        'github' => 'GitHub',
                    ],
                    'default' => $d['v2node_deploy_source'],
                    'rules' => 'in:panel,github',
                    'help' => '选「面板提供」时，节点从面板下载部署脚本和程序包，不用连 GitHub；由面板服务器从 GitHub 下载、校验并缓存。需要节点对接地址是 https，且部署脚本地址用默认值，否则按 GitHub 方式。部署页面可以临时切换。',
                ],
                'v2node_gh_proxy' => [
                    'label' => 'GitHub 加速前缀',
                    'type' => 'text',
                    'rules' => ['regex:/^https:\/\/[^\s\'"]+\/$/'],
                    'placeholder' => 'https://gh-proxy.com/',
                    'help' => '留空时自动判断：国内 IP 走 https://gh-proxy.com/，国外直连。填写后所有机器固定用这个前缀（以 / 结尾），并作为 --gh-proxy 传给脚本。',
                ],
                'v2node_audit_mode' => [
                    'label' => 'Audit 上报（防滥用）',
                    'type' => 'select',
                    'options' => [
                        'off' => '不下发（节点沿用本地 config.json 的 Audit 配置）',
                        'on' => '开启，由面板下发到所有 v2node 节点',
                        'force_off' => '强制关闭（即使节点本地开启）',
                    ],
                    'default' => $d['v2node_audit_mode'],
                    'rules' => 'in:off,on,force_off',
                    'help' => '随节点配置下发，节点下次拉取配置（默认 60 秒内）自动重载生效，无需登录节点。需要 leoch627/v2node 包含此功能的新版本，旧版本会忽略并继续用本地配置。',
                ],
                'v2node_audit_endpoint' => [
                    'label' => 'Audit 上报地址',
                    'type' => 'text',
                    'default' => $d['v2node_audit_endpoint'],
                    'rules' => ['regex:/^https?:\/\/\S+$/'],
                    'help' => 'v2board-analyzer 的 /api/ingest/node 地址，建议 https。',
                ],
                'v2node_audit_token' => [
                    'label' => 'Audit 上报 Token',
                    'type' => 'password',
                    'rules' => 'string|max:256',
                    'help' => '与 analyzer .env 的 NODE_INGEST_TOKEN 保持一致。',
                ],
                'v2node_audit_interval' => [
                    'label' => 'Audit 上报周期（秒）',
                    'type' => 'number',
                    'default' => $d['v2node_audit_interval'],
                    'rules' => 'integer|min:10|max:3600',
                ],
                'v2node_audit_max_dests' => [
                    'label' => '每用户每周期上报目标数上限',
                    'type' => 'number',
                    'default' => $d['v2node_audit_max_dests'],
                    'rules' => 'integer|min:1|max:1000',
                ],
            ],
        ];
    }

    /** Current value; empty/null falls back to the default (ExtSettings stores '' as null). */
    public static function value(string $key)
    {
        $value = config('v2board.' . $key);
        if ($value === null || $value === '') {
            return self::DEFAULTS[$key] ?? null;
        }
        return $value;
    }

    /** Base URL nodes download from when the panel serves the files; '' = not possible with these settings. */
    public static function panelBase(): string
    {
        $host = self::apiHost();
        // 脚本以 root 执行，只走 https；自定义脚本地址时面板没有对应的缓存
        if (stripos($host, 'https://') !== 0 || self::value('v2node_deploy_script_url') !== self::DEFAULT_SCRIPT_URL) {
            return '';
        }
        return $host . '/api/v1/guest/v2node';
    }

    public static function apiHost(): string
    {
        foreach ([config('v2board.v2node_api_host'), config('v2board.server_api_url'), config('v2board.app_url')] as $host) {
            if (is_string($host) && trim($host) !== '') {
                return rtrim(trim($host), '/');
            }
        }
        return '';
    }

    /**
     * The "audit" block sent to v2node in /api/v2/server/config, or null when
     * the panel does not manage audit (mode off, or on without a token).
     */
    public static function auditPayload(): ?array
    {
        $mode = self::value('v2node_audit_mode');
        if ($mode === 'force_off') {
            return ['enable' => false];
        }
        if ($mode !== 'on') {
            return null;
        }
        $endpoint = (string)self::value('v2node_audit_endpoint');
        $token = (string)self::value('v2node_audit_token');
        if ($endpoint === '' || $token === '') {
            return null; // 未配置完整：不下发，避免把节点上已有的本地配置覆盖成不可用的
        }
        return [
            'enable' => true,
            'endpoint' => $endpoint,
            'token' => $token,
            'interval' => (int)self::value('v2node_audit_interval'),
            'max_dests_per_user' => (int)self::value('v2node_audit_max_dests'),
        ];
    }
}
