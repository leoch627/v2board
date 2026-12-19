<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Result record of one bulk user operation (area: rbac / bulk ops). */
class BulkUserJob extends Model
{
    protected $table = 'v2_ext_bulk_job';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'filter' => 'array',
        'params' => 'array',
        'summary' => 'array',
        'admin_id' => 'integer',
        'matched' => 'integer',
        'succeeded' => 'integer',
        'skipped' => 'integer',
        'failed' => 'integer',
        'created_at' => 'integer',
        'finished_at' => 'integer',
    ];
}
