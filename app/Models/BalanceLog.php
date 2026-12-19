<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One balance change of a user (area: finance, see App\Ext\Finance\BalanceLedger). */
class BalanceLog extends Model
{
    protected $table = 'v2_balance_log';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'user_id' => 'integer',
        'delta' => 'integer',
        'balance_after' => 'integer',
        'operator_id' => 'integer',
        'created_at' => 'integer',
    ];
}
