<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One load sample reported by a node (area: nodes). */
class ExtNodeLoad extends Model
{
    protected $table = 'v2_ext_node_load';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'cpu' => 'float',
        'mem_total' => 'integer',
        'mem_used' => 'integer',
        'swap_total' => 'integer',
        'swap_used' => 'integer',
        'disk_total' => 'integer',
        'disk_used' => 'integer',
        'online' => 'integer',
        'recorded_at' => 'integer',
    ];
}
