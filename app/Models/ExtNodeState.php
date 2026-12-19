<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Alert state and per-node alert settings of one node (area: nodes). */
class ExtNodeState extends Model
{
    const STATUS_UNKNOWN = 0;
    const STATUS_ONLINE = 1;
    const STATUS_OFFLINE = 2;

    protected $table = 'v2_ext_node_state';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'status' => 'integer',
        'last_seen_at' => 'integer',
        'status_changed_at' => 'integer',
        'offline_notified' => 'integer',
        'offline_alert_at' => 'integer',
        'load_status' => 'integer',
        'load_notified' => 'integer',
        'load_alert_at' => 'integer',
        'muted' => 'integer',
        'mute_until' => 'integer',
        'cpu_threshold' => 'integer',
        'mem_threshold' => 'integer',
        'disk_threshold' => 'integer',
    ];

    public function isMuted(?int $now = null): bool
    {
        if (!$this->muted) return false;
        return $this->mute_until === null || $this->mute_until > ($now ?? time());
    }
}
