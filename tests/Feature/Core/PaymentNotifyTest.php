<?php

namespace Tests\Feature\Core;

use App\Models\Order;
use App\Models\User;

/** Regression tests for /guest/payment/notify (EPay gateway). */
class PaymentNotifyTest extends CoreTestCase
{
    private function pendingOrder(array $orderAttributes = [], array $userAttributes = []): array
    {
        $plan = $this->createPlan(['month_price' => 1000, 'transfer_enable' => 50]);
        $user = $this->createUser($userAttributes);
        $order = $this->createOrder($user, array_merge([
            'plan_id' => $plan->id,
            'period' => 'month_price',
            'type' => 1,
            'total_amount' => 1000,
        ], $orderAttributes));
        return [$plan, $user, $order];
    }

    public function testValidSignatureOpensOrder()
    {
        $payment = $this->createEpayPayment();
        [$plan, $user, $order] = $this->pendingOrder(['payment_id' => $payment->id]);

        $response = $this->notify($payment, $this->epaySign($this->epayNotifyParams($order)));
        $response->assertOk();
        $this->assertSame('success', $response->getContent());

        $order = $order->fresh();
        $this->assertSame(3, (int)$order->status); // paid + opened by the sync OrderHandleJob
        $this->assertSame('GW' . $order->trade_no, $order->callback_no);
        $this->assertNotNull($order->paid_at);

        $user = $user->fresh();
        $this->assertSame($plan->id, (int)$user->plan_id);
        $this->assertSame(50 * self::GB, (int)$user->transfer_enable);
        $this->assertGreaterThan(time() + 27 * 86400, $user->expired_at);
    }

    public function testBadSignatureIsRejected()
    {
        $payment = $this->createEpayPayment();
        [, $user, $order] = $this->pendingOrder();

        $params = $this->epaySign($this->epayNotifyParams($order));
        $params['sign'] = md5('forged');
        $this->notify($payment, $params)->assertStatus(500);

        // signed with another merchant key
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order), 'other-key'))->assertStatus(500);

        // params tampered after signing
        $params = $this->epaySign($this->epayNotifyParams($order));
        $params['out_trade_no'] = 'someone-elses-order';
        $this->notify($payment, $params)->assertStatus(500);

        $this->assertSame(0, (int)$order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);
    }

    public function testNonSuccessTradeStatusIsRejected()
    {
        $payment = $this->createEpayPayment();
        [, $user, $order] = $this->pendingOrder();

        foreach (['WAIT_BUYER_PAY', 'TRADE_CLOSED', ''] as $status) {
            $params = $this->epaySign($this->epayNotifyParams($order, ['trade_status' => $status]));
            $this->notify($payment, $params)->assertStatus(500);
        }
        $params = $this->epayNotifyParams($order);
        unset($params['trade_status']);
        $this->notify($payment, $this->epaySign($params))->assertStatus(500);

        $this->assertSame(0, (int)$order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);
    }

    public function testNonSuccessStatusFailsCleanly()
    {
        // EPay::notify returns the string 'fail' for a non-success status; the controller
        // must answer with its own 500 instead of crashing on a string offset (TypeError)
        $payment = $this->createEpayPayment();
        [, , $order] = $this->pendingOrder();
        $params = $this->epaySign($this->epayNotifyParams($order, ['trade_status' => 'WAIT_BUYER_PAY']));
        $this->withoutExceptionHandling();
        try {
            $this->notify($payment, $params);
            $this->fail('expected an HTTP 500');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(500, $e->getStatusCode());
        }
        $this->assertSame(0, (int)$order->fresh()->status);
    }

    public function testUnderpaidNotifyIsRejected()
    {
        $payment = $this->createEpayPayment();
        [, $user, $order] = $this->pendingOrder();

        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 9.99)))->assertStatus(500);
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 0.01)))->assertStatus(500);
        $this->assertSame(0, (int)$order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);

        // exact amount goes through
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 10.00)))->assertOk();
        $this->assertSame(3, (int)$order->fresh()->status);
    }

    public function testHandlingFeeMustBeCoveredByPaidAmount()
    {
        $payment = $this->createEpayPayment(['handling_fee_fixed' => 50]);
        [, , $order] = $this->pendingOrder(['handling_amount' => 50, 'payment_id' => $payment->id]);

        // paid the plan price but not the fee
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 10.00)))->assertStatus(500);
        $this->assertSame(0, (int)$order->fresh()->status);

        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 10.50)))->assertOk();
        $this->assertSame(3, (int)$order->fresh()->status);
    }

    public function testOverpaidAndFractionalAmountsAreAccepted()
    {
        $payment = $this->createEpayPayment();
        [, , $order] = $this->pendingOrder(['total_amount' => 1999]);
        // 19.99 * 100 is 1998.9999... in floating point; must not be treated as underpaid
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order, [], 19.99)))->assertOk();
        $this->assertSame(3, (int)$order->fresh()->status);

        [, , $order2] = $this->pendingOrder();
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order2, [], 12.00)))->assertOk();
        $this->assertSame(3, (int)$order2->fresh()->status);
    }

    public function testDuplicateNotifyIsIdempotent()
    {
        $payment = $this->createEpayPayment();
        [$plan, $user, $order] = $this->pendingOrder();
        $params = $this->epaySign($this->epayNotifyParams($order));

        $this->notify($payment, $params)->assertOk();
        $afterFirst = $user->fresh();
        $paidAt = $order->fresh()->paid_at;

        $second = $this->notify($payment, $params);
        $second->assertOk();
        $this->assertSame('success', $second->getContent()); // gateway must stop retrying

        $afterSecond = $user->fresh();
        $this->assertSame($afterFirst->expired_at, $afterSecond->expired_at); // not extended twice
        $this->assertSame((int)$afterFirst->transfer_enable, (int)$afterSecond->transfer_enable);
        $this->assertSame($paidAt, $order->fresh()->paid_at);
        $this->assertSame(1, Order::where('user_id', $user->id)->count());
    }

    public function testUnknownOrderIsRejected()
    {
        $payment = $this->createEpayPayment();
        $params = $this->epaySign([
            'pid' => '1001', 'trade_no' => 'GW1', 'out_trade_no' => 'does-not-exist', 'type' => 'alipay',
            'name' => 'x', 'money' => '10.00', 'trade_status' => 'TRADE_SUCCESS',
        ]);
        $this->notify($payment, $params)->assertStatus(500);
    }

    public function testWrongPaymentMethodOrGatewayIsRejected()
    {
        $payment = $this->createEpayPayment();
        [, $user, $order] = $this->pendingOrder();
        $params = $this->epaySign($this->epayNotifyParams($order));

        // the uuid belongs to an EPay gateway, not to the method in the URL
        $this->notify($payment, $params, 'EPayQrcode')->assertStatus(500);
        // a method class that does not exist
        $this->notify($payment, $params, 'NoSuchGateway')->assertStatus(500);
        // an unknown gateway uuid
        $this->post('/api/v1/guest/payment/notify/EPay/nosuchid', $params)->assertStatus(500);

        // a disabled gateway
        $disabled = $this->createEpayPayment(['enable' => 0]);
        $this->notify($disabled, $params)->assertStatus(500);

        $this->assertSame(0, (int)$order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);
    }

    public function testPaidOrCancelledOrderIsNotReopened()
    {
        $payment = $this->createEpayPayment();
        [, $user, $order] = $this->pendingOrder(['status' => 2]); // cancelled
        $this->notify($payment, $this->epaySign($this->epayNotifyParams($order)))->assertOk();
        $this->assertSame(2, (int)$order->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);
    }
}
