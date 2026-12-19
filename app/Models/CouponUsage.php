<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The coupon part of an order's discount (area: finance). discount_amount excludes the VIP discount. */
class CouponUsage extends Model
{
    protected $table = 'v2_coupon_usage';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'coupon_id' => 'integer',
        'user_id' => 'integer',
        'discount_amount' => 'integer',
        'created_at' => 'integer',
    ];
}
