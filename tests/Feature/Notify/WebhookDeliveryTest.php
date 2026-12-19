<?php

namespace Tests\Feature\Notify;

use App\Ext\Webhook\WebhookService;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class WebhookDeliveryTest extends WebhookTestCase
{
    private function hookRequests(string $urlPrefix = 'https://hooks.example.com'): array
    {
        return array_values(array_filter(array_map(function ($pair) {
            return $pair[0];
        }, Http::recorded()->all()), function (Request $r) use ($urlPrefix) {
            return strpos($r->url(), $urlPrefix) === 0;
        }));
    }

    public function testEventIsDeliveredSigned()
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
        $endpoint = $this->endpoint(['events' => ['ext.order.paid']]);
        $payload = ['order_id' => 5, 'trade_no' => 'T123', 'user_id' => 9, 'total_amount' => 1000, 'type' => 1];
        Event::dispatch('ext.order.paid', [$payload]);

        $requests = $this->hookRequests();
        $this->assertCount(1, $requests);
        /** @var Request $request */
        $request = $requests[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame('https://hooks.example.com/v2board', $request->url());
        $body = $request->body();
        $json = json_decode($body, true);
        $this->assertSame('ext.order.paid', $json['event']);
        $this->assertSame($payload, $json['data']);
        $delivery = WebhookDelivery::where('endpoint_id', $endpoint->id)->first();
        $this->assertSame($delivery->id, $json['id']);

        $timestamp = $request->header('X-V2board-Timestamp')[0];
        $this->assertEqualsWithDelta(time(), (int)$timestamp, 5);
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
        $this->assertSame($expected, $request->header('X-V2board-Signature')[0]);
        $this->assertSame('ext.order.paid', $request->header('X-V2board-Event')[0]);
        $this->assertSame((string)$delivery->id, $request->header('X-V2board-Delivery')[0]);
        $this->assertStringContainsString('application/json', $request->header('Content-Type')[0]);

        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(200, $delivery->response_code);
        $this->assertSame('ok', $delivery->response_body);
    }

    public function testOnlySubscribedEnabledEndpointsReceiveEvents()
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $all = $this->endpoint(['events' => ['*']]);
        $tickets = $this->endpoint(['url' => 'https://other.example.com/t', 'events' => ['ext.ticket.created']]);
        $disabled = $this->endpoint(['events' => ['*'], 'enabled' => 0]);

        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        Event::dispatch('ext.ticket.created', [['ticket_id' => 2]]);
        Event::dispatch('not.ext.event', [['x' => 1]]);

        $this->assertSame(['ext.order.paid', 'ext.ticket.created'], WebhookDelivery::where('endpoint_id', $all->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame(['ext.ticket.created'], WebhookDelivery::where('endpoint_id', $tickets->id)->pluck('event')->all());
        $this->assertSame(0, WebhookDelivery::where('endpoint_id', $disabled->id)->count());
        $this->assertCount(2, $this->hookRequests('https://hooks.example.com'));
        $this->assertCount(1, $this->hookRequests('https://other.example.com'));
    }

    public function testSensitiveKeysAreScrubbedFromPayload()
    {
        Queue::fake();
        $this->endpoint();
        Event::dispatch('ext.user.registered', [['user_id' => 1, 'email' => 'a@b.c', 'password' => 'x', 'token' => 'y', 'nested' => ['api_key' => 'z', 'ok' => 1]]]);
        $payload = json_decode(WebhookDelivery::first()->payload, true);
        $this->assertSame(['user_id' => 1, 'email' => 'a@b.c', 'nested' => ['ok' => 1]], $payload);
    }

    public function testFailuresAreRetriedWithBackoffThenMarkedFailed()
    {
        Queue::fake();
        config(['v2board.webhook_max_attempts' => 3]);
        Http::fake(['hooks.example.com/*' => Http::response('boom', 503)]);
        $this->endpoint();
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        Queue::assertPushedOn(DeliverWebhookJob::QUEUE, DeliverWebhookJob::class);
        $delivery = WebhookDelivery::first();

        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(503, $delivery->response_code);
        $this->assertSame('HTTP 503', $delivery->error);
        $this->assertEqualsWithDelta(time() + 10, $delivery->next_retry_at, 3);
        Queue::assertPushed(DeliverWebhookJob::class, function (DeliverWebhookJob $job) use ($delivery) {
            return $job->deliveryId() === $delivery->id && $job->delay !== null
                && abs($job->delay->getTimestamp() - (time() + 10)) <= 3;
        });

        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(2, $delivery->attempts);
        $this->assertEqualsWithDelta(time() + 60, $delivery->next_retry_at, 3);

        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(3, $delivery->attempts);
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->next_retry_at);
        Queue::assertPushed(DeliverWebhookJob::class, 3); // initial + 2 retries

        // a finished delivery is not attempted again by a stray job
        (new DeliverWebhookJob($delivery->id))->handle();
        $this->assertSame(3, $delivery->fresh()->attempts);
    }

    public function testRetryThenSuccess()
    {
        Queue::fake();
        Http::fakeSequence('hooks.example.com/*')->pushStatus(500)->push('fine', 204);
        $this->endpoint();
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        $delivery = WebhookDelivery::first();
        (new DeliverWebhookJob($delivery->id))->handle();
        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $delivery->status);
        $this->assertSame(2, $delivery->attempts);
        $this->assertSame(204, $delivery->response_code);
        $this->assertNull($delivery->error);
    }

    public function testConnectionErrorsAreRetried()
    {
        Queue::fake();
        Http::fake(function () {
            throw new ConnectionException('cURL error 7: Failed to connect');
        });
        $this->endpoint();
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        $delivery = WebhookDelivery::first();
        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->status);
        $this->assertStringContainsString('连接失败', $delivery->error);
        $this->assertSame(0, $delivery->response_code);
    }

    public function testBlockedTargetFailsWithoutRequestOrRetry()
    {
        Queue::fake();
        Http::fake();
        // DNS for the endpoint now points inside the network (rebinding / changed record)
        $this->dns['hooks.example.com'] = ['127.0.0.1'];
        $this->endpoint();
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        $delivery = WebhookDelivery::first();
        (new DeliverWebhookJob($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $delivery->status);
        $this->assertStringContainsString('127.0.0.1', $delivery->error);
        Http::assertNothingSent();
        Queue::assertPushed(DeliverWebhookJob::class, 1);

        // allowed by the admin setting
        config(['v2board.webhook_allow_private_ip' => 1]);
        Http::fake(['*' => Http::response('ok')]);
        Event::dispatch('ext.order.paid', [['order_id' => 2]]);
        $second = WebhookDelivery::orderBy('id', 'DESC')->first();
        (new DeliverWebhookJob($second->id))->handle();
        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $second->fresh()->status);
    }

    public function testConnectionIsPinnedAndRedirectsAreNotFollowed()
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);
        Queue::fake();
        $this->endpoint();
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        $delivery = WebhookDelivery::first();
        $options = null;
        Http::fake(function (Request $request, array $opts) use (&$options) {
            $options = $opts;
            return Http::response('', 302, ['Location' => 'http://127.0.0.1/']);
        });
        (new DeliverWebhookJob($delivery->id))->handle();
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(302, $delivery->fresh()->response_code);
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->fresh()->status);
    }

    public function testListenerErrorsNeverBreakTheCaller()
    {
        $this->endpoint();
        $this->mock(\Illuminate\Contracts\Bus\Dispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue down'));
        });
        Event::dispatch('ext.order.paid', [['order_id' => 1]]);
        $this->assertSame(1, WebhookDelivery::count()); // recorded, can be redelivered later
    }

    public function testCleanupRemovesOldFinishedDeliveries()
    {
        $endpoint = $this->endpoint();
        $old = WebhookService::createDelivery($endpoint, 'ext.order.paid', []);
        $oldPending = WebhookService::createDelivery($endpoint, 'ext.order.paid', []);
        $recent = WebhookService::createDelivery($endpoint, 'ext.order.paid', []);
        WebhookDelivery::whereIn('id', [$old->id, $oldPending->id])->update(['created_at' => time() - 40 * 86400]);
        WebhookDelivery::whereIn('id', [$old->id, $recent->id])->update(['status' => WebhookDelivery::STATUS_SUCCESS]);
        Artisan::call('webhook:cleanup');
        $this->assertSame([$oldPending->id, $recent->id], WebhookDelivery::orderBy('id')->pluck('id')->all());

        config(['v2board.webhook_log_retention_days' => 0]);
        WebhookDelivery::query()->update(['created_at' => 1, 'status' => 1]);
        Artisan::call('webhook:cleanup');
        $this->assertSame(2, WebhookDelivery::count());
    }
}
