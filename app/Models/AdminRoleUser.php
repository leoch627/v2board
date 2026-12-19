<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Role assignment of an admin user (area: rbac). One role per user; user_id is the primary key. */
class AdminRoleUser extends Model
{
    protected $table = 'v2_admin_role_user';
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $dateFormat = 'U';
    protected $guarded = [];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'user_id' => 'integer',
        'role_id' => 'integer',
        'assigned_by' => 'integer',
    ];
}
