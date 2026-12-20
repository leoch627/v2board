<?php

namespace App\Ext\V2node;

use App\Ext\Settings\V2nodeSettings;

/** Builds the one-line v2node deploy command shown in the admin UI. */
class DeployCommand
{
    const SCRIPT_TMP = '/root/v2node-deploy.sh';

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
        // 先下载到临时文件再执行：不依赖 bash 的进程替换（dash 等也能粘贴），下载失败时不会静默成功
        $cmd = sprintf(
            'curl -fsSL %s -o %s && bash %s --api-host %s --api-key %s --node-id %s',
            self::quote(self::scriptUrl()),
            self::SCRIPT_TMP,
            self::SCRIPT_TMP,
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
