<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscribeLog extends Model
{
    protected $table = 'v2_subscribe_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'created_at' => 'integer',
        'user_id' => 'integer',
    ];
}
