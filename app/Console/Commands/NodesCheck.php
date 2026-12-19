<?php

namespace App\Console\Commands;

use App\Ext\Nodes\NodeAlertService;
use Illuminate\Console\Command;

/**
 * Node offline/recovery and load alerts (area: nodes). Scheduled every minute;
 * does nothing unless enabled in 扩展设置 → 节点监控与告警.
 */
class NodesCheck extends Command
{
    protected $signature = 'nodes:check';
    protected $description = '节点掉线/恢复与负载告警检查';

    public function handle()
    {
        if (!NodeAlertService::offlineEnabled() && !NodeAlertService::loadEnabled()) {
            $this->line('node alerts are disabled');
            return 0;
        }
        $summary = (new NodeAlertService())->run();
        $this->line(sprintf(
            'checked %d nodes; offline: %s; recovered: %s; load alert: %s; load recovered: %s',
            $summary['checked'],
            implode(',', $summary['offline']) ?: '-',
            implode(',', $summary['recovered']) ?: '-',
            implode(',', $summary['load_alert']) ?: '-',
            implode(',', $summary['load_recovered']) ?: '-'
        ));
        return 0;
    }
}
