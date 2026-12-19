<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Settings\WebhookSettings;
use App\Ext\Webhook\UrlGuard;
use App\Ext\Webhook\WebhookException;
use App\Ext\Webhook\WebhookService;
use App\Http\Controllers\Controller;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Outgoing webhook endpoints, delivery log, test and redeliver (area: notify).
 * Signing secrets are write-only: responses only say whether one is set.
 */
class WebhookController extends Controller
{
    const DELIVERY_LIST_COLUMNS = ['id', 'endpoint_id', 'event', 'status', 'attempts', 'response_code', 'error', 'duration_ms', 'next_retry_at', 'redelivery_of', 'created_at', 'updated_at'];

    public function events()
    {
        $events = [];
        foreach (WebhookService::EVENTS as $name => $title) {
            $events[] = ['name' => $name, 'title' => $title];
        }
        return response(['data' => $events]);
    }

    public function fetch()
    {
        $endpoints = WebhookEndpoint::orderBy('id', 'DESC')->get();
        $last = WebhookDelivery::whereIn('id', function ($q) {
            $q->from('v2_webhook_delivery')->selectRaw('MAX(id)')->groupBy('endpoint_id');
        })->get(['id', 'endpoint_id', 'status', 'response_code', 'created_at'])->keyBy('endpoint_id');
        $failed = WebhookDelivery::where('status', WebhookDelivery::STATUS_FAILED)
            ->where('created_at', '>=', time() - 86400)
            ->groupBy('endpoint_id')
            ->select('endpoint_id', DB::raw('COUNT(*) as c'))
            ->pluck('c', 'endpoint_id');
        $data = $endpoints->map(function (WebhookEndpoint $endpoint) use ($last, $failed) {
            $row = $endpoint->toArray();
            $row['has_secret'] = $endpoint->secret !== null && $endpoint->secret !== '';
            $row['last_delivery'] = $last->get($endpoint->id);
            $row['failed_24h'] = (int)($failed[$endpoint->id] ?? 0);
            return $row;
        });
        return response(['data' => $data]);
    }

    public function save(Request $request)
    {
        $request->validate([
            'id' => 'nullable|integer|min:1',
            'name' => 'nullable|string|max:64',
            'url' => 'required|string|max:1024|url',
            'secret' => 'nullable|string|min:16|max:255',
            'events' => 'required|array|min:1',
            'events.*' => ['required', 'string', Rule::in(array_merge(['*'], array_keys(WebhookService::EVENTS)))],
            'enabled' => 'nullable|boolean',
        ]);
        $endpoint = $request->input('id') ? WebhookEndpoint::find((int)$request->input('id')) : new WebhookEndpoint();
        if (!$endpoint) {
            abort(500, 'Webhook 不存在');
        }
        if (!$endpoint->exists && !$request->input('secret')) {
            throw ValidationException::withMessages(['secret' => '请设置签名密钥（至少 16 位）']);
        }
        $this->guardUrl($request->input('url'));
        $endpoint->name = (string)$request->input('name', '');
        $endpoint->url = $request->input('url');
        if ($request->input('secret')) {
            $endpoint->secret = $request->input('secret');
        }
        $endpoint->events = array_values(array_unique($request->input('events')));
        $endpoint->enabled = $request->has('enabled') ? (int)(bool)$request->input('enabled') : ($endpoint->exists ? $endpoint->enabled : 1);
        if (!$endpoint->save()) {
            abort(500, '保存失败');
        }
        $row = $endpoint->fresh()->toArray();
        $row['has_secret'] = true;
        return response(['data' => $row]);
    }

    public function delete(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $endpoint = WebhookEndpoint::find((int)$request->input('id'));
        if (!$endpoint) {
            abort(500, 'Webhook 不存在');
        }
        DB::transaction(function () use ($endpoint) {
            WebhookDelivery::where('endpoint_id', $endpoint->id)->delete();
            $endpoint->delete();
        });
        return response(['data' => true]);
    }

    /** Sends a test event right away (one attempt, no retries) and returns the result. */
    public function test(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $endpoint = WebhookEndpoint::find((int)$request->input('id'));
        if (!$endpoint) {
            abort(500, 'Webhook 不存在');
        }
        $delivery = WebhookService::createDelivery($endpoint, WebhookService::TEST_EVENT, [
            'message' => '这是一条来自 ' . config('v2board.app_name', 'V2Board') . ' 的测试推送',
            'endpoint_id' => (int)$endpoint->id,
        ]);
        $result = WebhookService::attempt($delivery);
        $delivery->status = $result['ok'] ? WebhookDelivery::STATUS_SUCCESS : WebhookDelivery::STATUS_FAILED;
        $delivery->save();
        return response(['data' => $delivery->fresh()]);
    }

    public function deliveries(Request $request)
    {
        $request->validate([
            'endpoint_id' => 'nullable|integer|min:1',
            'event' => 'nullable|string|max:64',
            'status' => 'nullable|integer|in:0,1,2',
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
        ]);
        $current = (int)($request->input('current') ?: 1);
        $pageSize = (int)($request->input('page_size') ?: 20);
        $builder = WebhookDelivery::query();
        if ($request->input('endpoint_id')) $builder->where('endpoint_id', (int)$request->input('endpoint_id'));
        if ($request->input('event')) $builder->where('event', $request->input('event'));
        if ($request->input('status') !== null && $request->input('status') !== '') $builder->where('status', (int)$request->input('status'));
        $total = (clone $builder)->count();
        $rows = $builder->select(self::DELIVERY_LIST_COLUMNS)
            ->orderBy('id', 'DESC')
            ->forPage($current, $pageSize)
            ->get();
        return response(['data' => $rows, 'total' => $total]);
    }

    public function delivery(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $delivery = WebhookDelivery::find((int)$request->input('id'));
        if (!$delivery) {
            abort(404, '记录不存在');
        }
        $data = $delivery->toArray();
        $data['payload'] = json_decode($delivery->payload, true);
        $data['request_body'] = WebhookService::body($delivery);
        return response(['data' => $data]);
    }

    /** Queues a new delivery with the same event and payload (the original row is kept). */
    public function redeliver(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $original = WebhookDelivery::find((int)$request->input('id'));
        if (!$original) {
            abort(500, '记录不存在');
        }
        $endpoint = WebhookEndpoint::find($original->endpoint_id);
        if (!$endpoint) {
            abort(500, 'Webhook 不存在');
        }
        $delivery = WebhookService::createDelivery($endpoint, $original->event, json_decode($original->payload, true) ?: [], (int)$original->id);
        DeliverWebhookJob::dispatch($delivery->id);
        return response(['data' => $delivery->fresh()]);
    }

    private function guardUrl(string $url): void
    {
        try {
            UrlGuard::check($url, (bool)WebhookSettings::value('webhook_allow_private_ip'));
        } catch (WebhookException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
    }
}
