<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Outgoing webhook endpoint (area: notify). The signing secret is never serialized. */
class WebhookEndpoint extends Model
{
    protected $table = 'v2_webhook_endpoint';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['secret'];
    protected $casts = [
        'events' => 'array',
        'enabled' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function subscribes(string $event): bool
    {
        $events = (array)$this->events;
        return in_array('*', $events, true) || in_array($event, $events, true);
    }
}
