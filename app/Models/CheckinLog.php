<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily check-in record (area: notify). amount: MB for traffic, cents for balance. */
class CheckinLog extends Model
{
    protected $table = 'v2_checkin_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'user_id' => 'integer',
        'day' => 'integer',
        'amount' => 'integer',
        'created_at' => 'integer',
    ];
}
