<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Per-user notification channel preferences (area: notify). */
class NotifyPref extends Model
{
    protected $table = 'v2_notify_pref';
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $dateFormat = 'U';
    protected $guarded = [];
    protected $casts = [
        'user_id' => 'integer',
        'remind_expire_telegram' => 'integer',
        'remind_traffic_telegram' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
