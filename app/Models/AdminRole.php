<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Admin role (area: rbac). permissions is a JSON list such as ["ticket.*","user.read"]. */
class AdminRole extends Model
{
    protected $table = 'v2_admin_role';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'is_preset' => 'boolean',
        'permissions' => 'array',
    ];

    public function permissionList(): array
    {
        $list = $this->permissions;
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
