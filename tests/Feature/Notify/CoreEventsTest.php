<?php

namespace Tests\Feature\Notify;

use App\Models\Order;
use App\Models\Ticket;
use App\Models\WebhookDelivery;
use App\Services\OrderService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** Core flows fire the ext.* events, and a webhook endpoint receives them end to end. */
class CoreEventsTest extends WebhookTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the core ticket notifier reads $_SERVER['REMOTE_ADDR'] directly (unset under the CLI)
        $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }

    private function captured(string $event): array
    {
        $payloads = [];
        Event::assertDispatched($event, function ($name, $args) use (&$payloads) {
            $payloads[] = $args[0];
            return true;
        });
        return $payloads;
    }

    public function testRegisterFiresUserRegistered()
    {
        Event::fake(['ext.user.registered']);
        $this->postJson('/api/v1/passport/auth/register', ['email' => 'new.user@example.com', 'password' => 'password123'])->assertOk();
        [$payload] = $this->captured('ext.user.registered');
        $this->assertSame('new.user@example.com', $payload['email']);
        $this->assertIsInt($payload['user_id']);
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayNotHasKey('token', $payload);
    }

    public function testFailedRegisterFiresNothing()
    {
        Event::fake(['ext.user.registered']);
        $this->createUser(['email' => 'taken@example.com']);
        $this->postJson('/api/v1/passport/auth/register', ['email' => 'taken@example.com', 'password' => 'password123'])->assertStatus(500);
        Event::assertNotDispatched('ext.user.registered');
    }

    public function testOrderPaidFiresOnce()
    {
        Bus::fake();
        Event::fake(['ext.order.paid']);
        $user = $this->createUser();
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => 1, 'type' => 1, 'period' => 'month_price',
            'trade_no' => 'T' . uniqid(), 'total_amount' => 1500, 'status' => 0,
        ]);
        $this->assertTrue((new OrderService($order))->paid('cb-1'));
        $this->assertTrue((new OrderService($order->fresh()))->paid('cb-1')); // already paid: no second event
        $payloads = $this->captured('ext.order.paid');
        $this->assertCount(1, $payloads);
        $this->assertSame(['order_id' => $order->id, 'trade_no' => $order->trade_no, 'user_id' => $user->id, 'total_amount' => 1500, 'type' => 1],
            array_intersect_key($payloads[0], array_flip(['order_id', 'trade_no', 'user_id', 'total_amount', 'type'])));
    }

    public function testTicketCreatedAndRepliedByUserAndAdmin()
    {
        Event::fake(['ext.ticket.created', 'ext.ticket.replied']);
        Bus::fake([\App\Jobs\SendEmailJob::class]);
        $user = $this->createUser();
        $admin = $this->createAdmin();
        $this->postJson('/api/v1/user/ticket/save', ['subject' => '无法连接', 'level' => 1, 'message' => 'help'], $this->asUser($user))->assertOk();
        $ticket = Ticket::where('user_id', $user->id)->first();
        [$created] = $this->captured('ext.ticket.created');
        $this->assertSame(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'subject' => '无法连接'], array_intersect_key($created, array_flip(['ticket_id', 'user_id', 'subject'])));

        $this->postJson('/api/v1/' . $this->adminPath() . '/ticket/reply', ['id' => $ticket->id, 'message' => 'try again'], $this->asUser($admin))->assertOk();
        $this->postJson('/api/v1/user/ticket/reply', ['id' => $ticket->id, 'message' => 'still broken'], $this->asUser($user))->assertOk();
        $replies = $this->captured('ext.ticket.replied');
        $this->assertCount(2, $replies);
        $this->assertSame($admin->id, $replies[0]['reply_user_id']);
        $this->assertTrue($replies[0]['by_staff']);
        $this->assertSame($user->id, $replies[0]['user_id']);
        $this->assertSame($user->id, $replies[1]['reply_user_id']);
        $this->assertFalse($replies[1]['by_staff']);
        $this->assertSame('无法连接', $replies[1]['subject']);
    }

    public function testWithdrawTicketFiresCreated()
    {
        Event::fake(['ext.ticket.created']);
        config(['v2board.commission_withdraw_method' => ['alipay'], 'v2board.commission_withdraw_limit' => 1]);
        $user = $this->createUser(['commission_balance' => 10000]);
        $this->postJson('/api/v1/user/ticket/withdraw', ['withdraw_method' => 'alipay', 'withdraw_account' => 'acc@example.com'], $this->asUser($user))->assertOk();
        [$payload] = $this->captured('ext.ticket.created');
        $this->assertSame($user->id, $payload['user_id']);
        $this->assertStringNotContainsString('acc@example.com', json_encode($payload));
    }

    public function testRegistrationReachesWebhookEndToEnd()
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $this->endpoint(['events' => ['ext.user.registered']]);
        $this->postJson('/api/v1/passport/auth/register', ['email' => 'hook.user@example.com', 'password' => 'password123'])->assertOk();
        $delivery = WebhookDelivery::where('event', 'ext.user.registered')->first();
        $this->assertNotNull($delivery);
        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $delivery->status);
        $this->assertSame('hook.user@example.com', json_decode($delivery->payload, true)['email']);
    }
}
