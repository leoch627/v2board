<?php

namespace App\Ext\V2node;

use App\Ext\Settings\V2nodeSettings;

/** Builds the one-line v2node deploy command shown in the admin node list. */
class DeployCommand
{
    public static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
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
        return self::install($hasParent ? $parent : (int)$node['id']);
    }

    public static function install(int $nodeId): string
    {
        $cmd = 'bash <(curl -fsSL ' . V2nodeSettings::DEFAULT_SCRIPT_URL . ')'
            . ' --api-host ' . self::quote(V2nodeSettings::apiHost())
            . ' --node-id ' . $nodeId
            . ' --api-key ' . self::quote((string)config('v2board.server_token', ''));
        $token = V2nodeSettings::value('audit_token');
        if ($token === '') {
            return $cmd;
        }
        $cmd .= ' --audit-token ' . self::quote($token);
        $endpoint = V2nodeSettings::value('audit_endpoint');
        // 脚本自带默认上报地址，改过才需要写进命令
        return in_array($endpoint, ['', V2nodeSettings::DEFAULT_AUDIT_ENDPOINT], true) ? $cmd : $cmd . ' --audit-endpoint ' . self::quote($endpoint);
    }
}
