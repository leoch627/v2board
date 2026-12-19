<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Extra restrictions of a coupon, keyed by coupon_id (area: finance, see App\Ext\Finance\CouponRules). */
class CouponRule extends Model
{
    protected $table = 'v2_coupon_rule';
    protected $primaryKey = 'coupon_id';
    public $incrementing = false;
    protected $dateFormat = 'U';
    protected $guarded = [];
    protected $casts = [
        'coupon_id' => 'integer',
        'new_user_only' => 'integer',
        'first_order_only' => 'integer',
        'payment_ids' => 'array',
        'allow_vip_stack' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
