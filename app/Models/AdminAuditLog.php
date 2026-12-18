<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminAuditLog extends Model
{
    protected $table = 'v2_admin_audit_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'created_at' => 'integer',
        'admin_id' => 'integer',
        'status_code' => 'integer',
    ];
}
