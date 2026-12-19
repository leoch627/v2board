<?php

namespace App\Ext\PublicConfig;

use App\Ext\Settings\NodesSettings;

/** Whether the user panel "分节点流量" is shown. No secrets. */
class Nodes
{
    public static function get(string $mode): array
    {
        if ($mode !== 'user') {
            return [];
        }
        return ['nodes' => [
            'user_traffic' => NodesSettings::on('node_user_stat_user_visible'),
        ]];
    }
}
