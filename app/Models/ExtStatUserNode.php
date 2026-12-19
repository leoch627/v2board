<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily traffic of one user on one node (area: nodes). */
class ExtStatUserNode extends Model
{
    protected $table = 'v2_ext_stat_user_node';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
