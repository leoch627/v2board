<?php

namespace App\Ext\Settings;

/** v2node 部署与 Audit 下发的设置，来自 config/v2node.php（.env）。 */
class V2nodeSettings
{
    const DEFAULT_SCRIPT_URL = 'https://raw.githubusercontent.com/leoch627/v2node/main/script/deploy.sh';

    public static function value(string $key): string
    {
        return trim((string)config('v2node.' . $key));
    }

    /** Fixed GitHub proxy prefix ending in '/', '' = decide by country. */
    public static function ghProxy(): string
    {
        $proxy = self::value('gh_proxy');
        return preg_match('#^https://\S+$#', $proxy) ? rtrim($proxy, '/') . '/' : '';
    }

    /** Base URL nodes download from; '' when the panel cannot serve them (the script runs as root, so https only). */
    public static function panelBase(): string
    {
        $host = self::apiHost();
        return stripos($host, 'https://') === 0 ? $host . '/api/v1/guest/v2node' : '';
    }

    public static function apiHost(): string
    {
        foreach ([config('v2node.api_host'), config('v2board.server_api_url'), config('v2board.app_url')] as $host) {
            if (is_string($host) && trim($host) !== '') {
                return rtrim(trim($host), '/');
            }
        }
        return '';
    }

    /**
     * Extra keys for the /api/v2/server/config response. Empty array unless audit is
     * configured, so the response (and its ETag) is unchanged by default.
     */
    public static function nodeConfig(): array
    {
        $mode = self::value('audit_mode');
        if ($mode === 'force_off') {
            return ['audit' => ['enable' => false]];
        }
        $endpoint = self::value('audit_endpoint');
        $token = self::value('audit_token');
        // 没配置完整就不下发，避免把节点上已有的本地配置覆盖成不可用的
        if ($mode !== 'on' || $token === '' || !preg_match('#^https?://\S+$#', $endpoint)) {
            return [];
        }
        return ['audit' => [
            'enable' => true,
            'endpoint' => $endpoint,
            'token' => $token,
            'interval' => min(3600, max(10, (int)self::value('audit_interval') ?: 60)),
            'max_dests_per_user' => min(1000, max(1, (int)self::value('audit_max_dests') ?: 50)),
        ]];
    }
}
