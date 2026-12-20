<?php

namespace App\Ext\V2node;

use App\Ext\Settings\V2nodeSettings;

/** Builds the one-line v2node deploy command shown in the admin UI. */
class DeployCommand
{
    public static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    public static function scriptUrl(): string
    {
        $proxy = (string)V2nodeSettings::value('v2node_gh_proxy');
        return $proxy . V2nodeSettings::value('v2node_deploy_script_url');
    }

    /** @param int[] $nodeIds */
    public static function install(array $nodeIds): string
    {
        $ids = implode(',', array_values(array_unique(array_map('intval', $nodeIds))));
        $cmd = sprintf(
            'bash <(curl -fsSL %s) --api-host %s --api-key %s --node-id %s',
            self::quote(self::scriptUrl()),
            self::quote(V2nodeSettings::apiHost()),
            self::quote((string)config('v2board.server_token', '')),
            $ids
        );
        $proxy = (string)V2nodeSettings::value('v2node_gh_proxy');
        if ($proxy !== '') {
            $cmd .= ' --gh-proxy ' . self::quote($proxy);
        }
        return $cmd;
    }
}
