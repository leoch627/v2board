<?php

namespace App\Ext\Nodes;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Adds one traffic push of a node to v2_ext_stat_user_node (queue: stat). */
class RecordUserNodeTrafficJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $timeout = 60;

    protected $data;
    protected $serverType;
    protected $serverId;
    protected $rate;
    protected $recordAt;

    public function __construct(array $data, string $serverType, int $serverId, $rate, int $recordAt)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->serverType = $serverType;
        $this->serverId = $serverId;
        $this->rate = $rate;
        $this->recordAt = $recordAt;
    }

    public function handle()
    {
        UserNodeTraffic::record($this->data, $this->serverType, $this->serverId, $this->rate, $this->recordAt);
    }
}
