<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A (partial) refund of an order (area: finance, see App\Ext\Finance\RefundService). */
class OrderRefund extends Model
{
    protected $table = 'v2_order_refund';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'order_id' => 'integer',
        'user_id' => 'integer',
        'amount' => 'integer',
        'plan_revoked' => 'integer',
        'commission_reduced' => 'integer',
        'commission_target' => 'integer',
        'commission_clawback' => 'integer',
        'clawback_detail' => 'array',
        'balance_deducted' => 'integer',
        'operator_id' => 'integer',
        'created_at' => 'integer',
    ];
}
