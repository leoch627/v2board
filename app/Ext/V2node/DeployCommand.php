<?php

namespace App\Ext\V2node;

use App\Ext\Settings\V2nodeSettings;

/** Builds the one-line v2node deploy command shown in the admin node list. */
class DeployCommand
{
    const SCRIPT_TMP = '/root/v2node-deploy.sh';
    const CN_MIRROR = 'https://gh-proxy.com/';

    public static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    public static function scriptUrl(): string
    {
        return V2nodeSettings::ghProxy() . V2nodeSettings::DEFAULT_SCRIPT_URL;
    }

    /**
     * Shell snippet that downloads the deploy script to SCRIPT_TMP.
     * Without a configured proxy the machine's country decides the source:
     * CN = mirror then direct, other countries = direct only, unknown = direct then mirror.
     * Runs in a subshell so no variables leak.
     */
    public static function fetch(): string
    {
        $url = V2nodeSettings::DEFAULT_SCRIPT_URL;
        if (V2nodeSettings::ghProxy() !== '') {
            return 'curl -fsSL ' . self::quote(self::scriptUrl()) . ' -o ' . self::SCRIPT_TMP;
        }
        return '(U=' . self::quote($url) . '; M=' . self::CN_MIRROR . '; '
            . 'L=$(curl -fsS -m 4 https://www.cloudflare.com/cdn-cgi/trace 2>/dev/null | sed -n "s/^loc=//p"); '
            . 'case "$L" in ""|XX) L=$(curl -fsS -m 4 https://ipinfo.io/country 2>/dev/null);; esac; '
            . 'case "$L" in CN) A=$M$U; B=$U;; [A-Z][A-Z]) A=$U; B=$U;; *) A=$U; B=$M$U;; esac; '
            . 'curl -fsSL --connect-timeout 10 -m 60 "$A" -o ' . self::SCRIPT_TMP
            . ' || curl -fsSL --connect-timeout 10 -m 60 "$B" -o ' . self::SCRIPT_TMP . ')';
    }

    /** Panel base URL when the panel is the chosen source, '' for GitHub mode. */
    public static function panelBase(): string
    {
        return V2nodeSettings::value('deploy_source') === 'github' ? '' : V2nodeSettings::panelBase();
    }

    /** fetch(), preceded by the panel's own copy when the panel is the chosen source. */
    public static function fetchScript(): string
    {
        $base = self::panelBase();
        if ($base === '') {
            return self::fetch();
        }
        return '(curl -fsSL --connect-timeout 10 -m 60 ' . self::quote($base . '/deploy.sh') . ' -o ' . self::SCRIPT_TMP
            . ' || ' . self::fetch() . ')';
    }

    /**
     * Command for one row of the admin node list, or null to keep the upstream command.
     * A child node is deployed with its parent's ID; if the parent is gone it uses its own.
     */
    public static function forNode(array $node, array $nodes): ?string
    {
        if (V2nodeSettings::value('deploy_source') === 'off') {
            return null;
        }
        $parent = (int)($node['parent_id'] ?? 0);
        $hasParent = $parent && in_array($parent, array_map('intval', array_column($nodes, 'id')), true);
        return self::install([$hasParent ? $parent : (int)$node['id']]);
    }

    /** @param int[] $nodeIds */
    public static function install(array $nodeIds): string
    {
        $ids = implode(',', array_values(array_unique(array_map('intval', $nodeIds))));
        // 先下载到临时文件再执行：不依赖 bash 的进程替换（dash 等也能粘贴），下载失败时不会静默成功
        $cmd = sprintf(
            '%s && bash %s --api-host %s --api-key %s --node-id %s',
            self::fetchScript(),
            self::SCRIPT_TMP,
            self::quote(V2nodeSettings::apiHost()),
            self::quote((string)config('v2board.server_token', '')),
            $ids
        );
        $base = self::panelBase();
        if ($base !== '') {
            $cmd .= ' --pkg-base ' . self::quote($base);
        }
        $proxy = V2nodeSettings::ghProxy();
        if ($proxy !== '') {
            $cmd .= ' --gh-proxy ' . self::quote($proxy);
        }
        return $cmd;
    }
}
