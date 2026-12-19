<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One webhook delivery and its latest attempt result (area: notify). */
class WebhookDelivery extends Model
{
    const STATUS_PENDING = 0;
    const STATUS_SUCCESS = 1;
    const STATUS_FAILED = 2;

    protected $table = 'v2_webhook_delivery';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'endpoint_id' => 'integer',
        'status' => 'integer',
        'attempts' => 'integer',
        'response_code' => 'integer',
        'duration_ms' => 'integer',
        'next_retry_at' => 'integer',
        'redelivery_of' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
