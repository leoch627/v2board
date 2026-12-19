<?php

namespace Tests\Feature\Notify;

use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class WebhookAdminTest extends WebhookTestCase
{
    public function testNonAdminIsRejected()
    {
        $user = $this->createUser();
        $this->getJson($this->adminUrl('/ext/webhook/fetch'), $this->asUser($user))->assertStatus(403);
        $this->postJson($this->adminUrl('/ext/webhook/save'), [], $this->asUser($user))->assertStatus(403);
        $this->getJson($this->adminUrl('/ext/webhook/fetch'))->assertStatus(403);
    }

    public function testCreateUpdateFetchNeverExposesSecret()
    {
        $admin = $this->asUser($this->createAdmin());
        $res = $this->postJson($this->adminUrl('/ext/webhook/save'), [
            'name' => 'crm', 'url' => 'https://hooks.example.com/in', 'secret' => self::SECRET,
            'events' => ['ext.order.paid', 'ext.user.registered'],
        ], $admin)->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());
        $id = $res->json('data.id');
        $endpoint = WebhookEndpoint::find($id);
        $this->assertSame(self::SECRET, $endpoint->secret);
        $this->assertSame(1, $endpoint->enabled);
        $this->assertSame(['ext.order.paid', 'ext.user.registered'], $endpoint->events);

        // update without secret keeps it
        $this->postJson($this->adminUrl('/ext/webhook/save'), [
            'id' => $id, 'name' => 'crm2', 'url' => 'https://other.example.com/in', 'events' => ['*'], 'enabled' => 0,
        ], $admin)->assertOk();
        $endpoint->refresh();
        $this->assertSame(self::SECRET, $endpoint->secret);
        $this->assertSame('crm2', $endpoint->name);
        $this->assertSame(0, $endpoint->enabled);
        $this->assertSame(['*'], $endpoint->events);

        $fetch = $this->getJson($this->adminUrl('/ext/webhook/fetch'), $admin)->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $fetch->getContent());
        $this->assertTrue($fetch->json('data.0.has_secret'));
        $this->assertSame('https://other.example.com/in', $fetch->json('data.0.url'));
    }

    public function testSaveValidation()
    {
        $admin = $this->asUser($this->createAdmin());
        $base = ['url' => 'https://hooks.example.com/in', 'secret' => self::SECRET, 'events' => ['*']];
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['secret' => null]), $admin)->assertStatus(422)->assertJsonValidationErrors('secret');
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['secret' => 'short']), $admin)->assertStatus(422);
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['events' => ['ext.nope']]), $admin)->assertStatus(422);
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['events' => []]), $admin)->assertStatus(422);
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['url' => 'ftp://hooks.example.com/']), $admin)->assertStatus(422);
        // SSRF guard on save
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['url' => 'http://169.254.169.254/latest']), $admin)
            ->assertStatus(422)->assertJsonValidationErrors('url');
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['url' => 'http://internal.example.com/']), $admin)->assertStatus(422);
        $this->assertSame(0, WebhookEndpoint::count());
        config(['v2board.webhook_allow_private_ip' => 1]);
        $this->postJson($this->adminUrl('/ext/webhook/save'), array_merge($base, ['url' => 'http://internal.example.com/']), $admin)->assertOk();
        $this->assertSame(1, WebhookEndpoint::count());
    }

    public function testSendTestReportsResult()
    {
        $admin = $this->asUser($this->createAdmin());
        $endpoint = $this->endpoint(['events' => ['ext.order.paid']]);
        Http::fake(['hooks.example.com/*' => Http::response('{"ok":true}', 200)]);
        $res = $this->postJson($this->adminUrl('/ext/webhook/test'), ['id' => $endpoint->id], $admin)->assertOk();
        $this->assertSame(1, $res->json('data.status'));
        $this->assertSame(200, $res->json('data.response_code'));
        $this->assertSame('ext.webhook.test', $res->json('data.event'));
        Http::assertSent(function (Request $r) {
            return $r->header('X-V2board-Event')[0] === 'ext.webhook.test' && json_decode($r->body(), true)['event'] === 'ext.webhook.test';
        });

        Http::fake(['other.example.com/*' => Http::response('nope', 500)]);
        Queue::fake();
        $broken = $this->endpoint(['url' => 'https://other.example.com/x']);
        $res = $this->postJson($this->adminUrl('/ext/webhook/test'), ['id' => $broken->id], $admin)->assertOk();
        $this->assertSame(2, $res->json('data.status'));
        $this->assertSame(500, $res->json('data.response_code'));
        Queue::assertNothingPushed(); // a test send is never retried
    }

    public function testDeliveryLogDetailAndRedeliver()
    {
        Queue::fake();
        $admin = $this->asUser($this->createAdmin());
        $endpoint = $this->endpoint();
        \Illuminate\Support\Facades\Event::dispatch('ext.ticket.created', [['ticket_id' => 7, 'user_id' => 1, 'subject' => '帮助']]);
        \Illuminate\Support\Facades\Event::dispatch('ext.order.paid', [['order_id' => 3]]);
        $original = WebhookDelivery::where('event', 'ext.ticket.created')->first();
        $original->update(['status' => WebhookDelivery::STATUS_FAILED, 'attempts' => 5, 'response_code' => 500]);

        $list = $this->getJson($this->adminUrl('/ext/webhook/deliveries?endpoint_id=' . $endpoint->id . '&status=2'), $admin)->assertOk();
        $this->assertSame(1, $list->json('total'));
        $this->assertSame($original->id, $list->json('data.0.id'));
        $this->assertArrayNotHasKey('payload', $list->json('data.0'));
        $this->assertSame(2, $this->getJson($this->adminUrl('/ext/webhook/deliveries'), $admin)->json('total'));
        $this->assertSame(1, $this->getJson($this->adminUrl('/ext/webhook/deliveries?event=ext.order.paid'), $admin)->json('total'));

        $detail = $this->getJson($this->adminUrl('/ext/webhook/delivery?id=' . $original->id), $admin)->assertOk();
        $this->assertSame('帮助', $detail->json('data.payload.subject'));
        $this->assertSame('ext.ticket.created', json_decode($detail->json('data.request_body'), true)['event']);

        $res = $this->postJson($this->adminUrl('/ext/webhook/redeliver'), ['id' => $original->id], $admin)->assertOk();
        $new = WebhookDelivery::find($res->json('data.id'));
        $this->assertNotSame($original->id, $new->id);
        $this->assertSame($original->id, $new->redelivery_of);
        $this->assertSame($original->payload, $new->payload);
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $new->status);
        $this->assertSame(0, $new->attempts);
        Queue::assertPushed(DeliverWebhookJob::class, function ($job) use ($new) {
            return $job->deliveryId() === $new->id;
        });
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $original->fresh()->status);
    }

    public function testDeleteRemovesEndpointAndLog()
    {
        Queue::fake();
        $admin = $this->asUser($this->createAdmin());
        $endpoint = $this->endpoint();
        \Illuminate\Support\Facades\Event::dispatch('ext.order.paid', [['order_id' => 3]]);
        $this->postJson($this->adminUrl('/ext/webhook/delete'), ['id' => $endpoint->id], $admin)->assertOk();
        $this->assertSame(0, WebhookEndpoint::count());
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function testEventsList()
    {
        $admin = $this->asUser($this->createAdmin());
        $names = array_column($this->getJson($this->adminUrl('/ext/webhook/events'), $admin)->assertOk()->json('data'), 'name');
        foreach (['ext.order.paid', 'ext.order.refunded', 'ext.user.registered', 'ext.ticket.created', 'ext.ticket.replied', 'ext.node.offline',
                     'ext.node.recovered', 'ext.subscribe.leak_detected', 'ext.balance.changed', 'ext.account.deleted'] as $event) {
            $this->assertContains($event, $names);
        }
    }
}
