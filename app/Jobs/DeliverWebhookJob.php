<?php

namespace App\Jobs;

use App\Ext\Webhook\WebhookService;
use App\Models\WebhookDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one webhook delivery (area: notify). On failure it re-dispatches itself with a delay
 * (WebhookService::BACKOFF) until webhook_max_attempts is reached, then marks the delivery failed.
 * Retries are tracked on the delivery row, so Horizon's own tries=1 does not matter.
 */
class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const QUEUE = 'ext_webhook';

    public $tries = 1;
    public $timeout = 60;

    protected $deliveryId;

    public function __construct(int $deliveryId)
    {
        $this->onQueue(self::QUEUE);
        $this->deliveryId = $deliveryId;
    }

    public function deliveryId(): int
    {
        return $this->deliveryId;
    }

    public function handle()
    {
        $delivery = WebhookDelivery::find($this->deliveryId);
        if (!$delivery || (int)$delivery->status !== WebhookDelivery::STATUS_PENDING) return;

        $result = WebhookService::attempt($delivery);
        if ($result['ok']) return;

        if ($result['retryable'] && $delivery->attempts < WebhookService::maxAttempts()) {
            $delay = WebhookService::backoff($delivery->attempts);
            $delivery->next_retry_at = time() + $delay;
            $delivery->save();
            self::dispatch($delivery->id)->delay(now()->addSeconds($delay));
            return;
        }
        $delivery->status = WebhookDelivery::STATUS_FAILED;
        $delivery->save();
    }
}
