<?php

namespace App\Ext\Webhook;

use App\Ext\Settings\WebhookSettings;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Generic outgoing webhooks (area: notify).
 *
 * Listens to every "ext.*" event (see briefs/events.md), stores one delivery row per subscribed
 * endpoint and sends it from a queued job (queue "ext_webhook").
 *
 * Request: POST JSON {"id", "event", "created_at", "data"} with headers
 *   X-V2board-Event, X-V2board-Delivery, X-V2board-Timestamp,
 *   X-V2board-Signature: sha256=<hex HMAC-SHA256(secret, "<timestamp>.<raw body>")>
 */
class WebhookService
{
    const TEST_EVENT = 'ext.webhook.test';

    /** Subscribable events => description (anything under ext.* is delivered if subscribed via "*"). */
    const EVENTS = [
        'ext.user.registered' => '用户注册',
        'ext.order.paid' => '订单支付成功',
        'ext.order.refunded' => '订单退款',
        'ext.ticket.created' => '新工单',
        'ext.ticket.replied' => '工单回复',
        'ext.node.offline' => '节点离线',
        'ext.node.recovered' => '节点恢复',
        'ext.subscribe.leak_detected' => '订阅泄露检测',
        'ext.balance.changed' => '余额变动',
        'ext.account.deleted' => '账户注销',
        'ext.node.load_alert' => '节点负载告警',
        'ext.node.load_recovered' => '节点负载恢复',
        'ext.backup.completed' => '数据库备份完成',
        'ext.backup.failed' => '数据库备份失败',
        'ext.auth.two_factor_changed' => '两步验证变更',
        'ext.user.login' => '用户登录',
    ];

    /** Retry delays in seconds after attempt 1, 2, 3, ... */
    const BACKOFF = [10, 60, 300, 1800, 7200, 21600, 43200, 86400, 86400];

    /** Payload keys that are never forwarded, whatever an event carries. */
    const SENSITIVE_KEY = '/(password|passwd|secret|token|private_key|api_key|auth)/i';

    const RESPONSE_BODY_LIMIT = 2000;

    public static function register(): void
    {
        Event::listen('ext.*', function (string $event, array $data) {
            self::handleEvent($event, $data);
        });
    }

    /** Wildcard listener: never lets a webhook problem break the core flow that fired the event. */
    public static function handleEvent(string $event, array $data): void
    {
        if ($event === self::TEST_EVENT) return;
        try {
            $payload = isset($data[0]) && is_array($data[0]) ? $data[0] : [];
            foreach (WebhookEndpoint::where('enabled', 1)->get() as $endpoint) {
                if (!$endpoint->subscribes($event)) continue;
                $delivery = self::createDelivery($endpoint, $event, $payload);
                DeliverWebhookJob::dispatch($delivery->id);
            }
        } catch (\Throwable $e) {
            Log::warning('webhook dispatch failed for ' . $event . ': ' . $e->getMessage());
        }
    }

    public static function createDelivery(WebhookEndpoint $endpoint, string $event, array $payload, ?int $redeliveryOf = null): WebhookDelivery
    {
        return WebhookDelivery::create([
            'endpoint_id' => $endpoint->id,
            'event' => substr($event, 0, 64),
            'payload' => json_encode(self::scrub($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => WebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
            'redelivery_of' => $redeliveryOf,
        ]);
    }

    public static function scrub(array $payload): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key)) continue;
            if (is_object($value)) $value = json_decode(json_encode($value), true);
            $out[$key] = is_array($value) ? self::scrub($value) : $value;
        }
        return $out;
    }

    public static function body(WebhookDelivery $delivery): string
    {
        return json_encode([
            'id' => (int)$delivery->id,
            'event' => $delivery->event,
            'created_at' => (int)$delivery->getRawOriginal('created_at'),
            'data' => json_decode($delivery->payload, true) ?: new \stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function maxAttempts(): int
    {
        return max(1, min(10, (int)WebhookSettings::value('webhook_max_attempts')));
    }

    public static function backoff(int $attempt): int
    {
        return self::BACKOFF[min(max($attempt, 1), count(self::BACKOFF)) - 1];
    }

    /**
     * Makes one HTTP attempt and records its result on the delivery row (attempts, code, body, error).
     * Does not schedule retries (see DeliverWebhookJob).
     *
     * @return array{ok: bool, retryable: bool}
     */
    public static function attempt(WebhookDelivery $delivery): array
    {
        $endpoint = WebhookEndpoint::find($delivery->endpoint_id);
        $delivery->attempts = (int)$delivery->attempts + 1;
        $delivery->response_code = 0;
        $delivery->response_body = null;
        $delivery->error = null;
        $delivery->next_retry_at = null;
        if (!$endpoint) {
            $delivery->error = 'endpoint deleted';
            $delivery->save();
            return ['ok' => false, 'retryable' => false];
        }
        try {
            $target = UrlGuard::check($endpoint->url, (bool)WebhookSettings::value('webhook_allow_private_ip'));
        } catch (WebhookException $e) {
            $delivery->error = mb_substr($e->getMessage(), 0, 255);
            $delivery->save();
            return ['ok' => false, 'retryable' => false];
        }

        $body = self::body($delivery);
        $timestamp = time();
        $options = ['allow_redirects' => false];
        if (!$target['ip_literal'] && defined('CURLOPT_RESOLVE')) {
            // connect to the address that passed the check (no DNS rebinding between check and request)
            $ip = strpos($target['ip'], ':') !== false ? '[' . $target['ip'] . ']' : $target['ip'];
            $options['curl'] = [CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip]];
        }
        $started = microtime(true);
        try {
            $response = Http::withOptions($options)
                ->timeout((int)WebhookSettings::value('webhook_timeout'))
                ->withHeaders([
                    'User-Agent' => 'V2Board-Webhook/1.0',
                    'X-V2board-Event' => $delivery->event,
                    'X-V2board-Delivery' => (string)$delivery->id,
                    'X-V2board-Timestamp' => (string)$timestamp,
                    'X-V2board-Signature' => self::sign((string)$endpoint->secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);
            $delivery->duration_ms = (int)round((microtime(true) - $started) * 1000);
            $delivery->response_code = $response->status();
            $delivery->response_body = mb_substr((string)$response->body(), 0, self::RESPONSE_BODY_LIMIT);
            $ok = $response->successful();
            if (!$ok) $delivery->error = 'HTTP ' . $response->status();
        } catch (\Throwable $e) {
            $delivery->duration_ms = (int)round((microtime(true) - $started) * 1000);
            $delivery->error = mb_substr(get_class($e) === \Illuminate\Http\Client\ConnectionException::class ? '连接失败: ' . $e->getMessage() : $e->getMessage(), 0, 255);
            $ok = false;
        }
        $delivery->status = $ok ? WebhookDelivery::STATUS_SUCCESS : $delivery->status;
        $delivery->save();
        return ['ok' => $ok, 'retryable' => !$ok];
    }
}
