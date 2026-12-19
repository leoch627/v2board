<?php

namespace App\Console\Commands;

use App\Ext\Settings\NodesSettings;
use App\Models\ExtNodeLoad;
use App\Models\ExtStatUserNode;
use Illuminate\Console\Command;

/** Deletes node load samples and per-user per-node traffic older than their retention (area: nodes). */
class NodesCleanup extends Command
{
    protected $signature = 'nodes:cleanup';
    protected $description = '清理过期的节点负载记录与分节点流量';

    public function handle()
    {
        $loadDays = max(1, NodesSettings::int('node_load_retention_days'));
        $loads = ExtNodeLoad::where('recorded_at', '<', time() - $loadDays * 86400)->delete();
        $stats = 0;
        $statDays = NodesSettings::int('node_user_stat_retention_days');
        if ($statDays > 0) {
            $stats = ExtStatUserNode::where('record_at', '<', strtotime(date('Y-m-d')) - $statDays * 86400)->delete();
        }
        $this->line("deleted {$loads} load samples, {$stats} user/node traffic rows");
        return 0;
    }
}
