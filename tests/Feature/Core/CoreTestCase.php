<?php

namespace Tests\Feature\Core;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Utils\Helper;
use Tests\DatabaseTestCase;

/**
 * Shared fixtures for the core-flow regression tests (orders, payments,
 * commission, subscription). Queue is sync in tests, so a paid order is
 * opened by OrderHandleJob right inside the notify request.
 */
abstract class CoreTestCase extends DatabaseTestCase
{
    const GB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.rate_limit_enable' => 0,
            'v2board.telegram_bot_enable' => 0,
            'v2board.new_order_event_id' => 0,
            'v2board.renew_order_event_id' => 0,
            'v2board.change_order_event_id' => 0,
            'v2board.surplus_enable' => 1,
            'v2board.plan_change_enable' => 1,
            'v2board.commission_first_time_enable' => 1,
            'v2board.commission_auto_check_enable' => 1,
            'v2board.commission_distribution_enable' => 0,
            'v2board.withdraw_close_enable' => 0,
            'v2board.invite_commission' => 10,
            'v2board.deposit_bounus' => [],
        ]);
    }

    protected function createPlan(array $attributes = []): Plan
    {
        $plan = new Plan();
        $plan->forceFill(array_merge([
            'group_id' => 1,
            'transfer_enable' => 100,
            'device_limit' => null,
            'name' => 'Plan ' . uniqid(),
            'speed_limit' => null,
            'show' => 1,
            'renew' => 1,
            'month_price' => 1000,
        ], $attributes));
        $plan->save();
        return $plan->fresh();
    }

    protected function createOrder(User $user, array $attributes = []): Order
    {
        $order = new Order();
        $order->forceFill(array_merge([
            'user_id' => $user->id,
            'plan_id' => 0,
            'type' => 1,
            'period' => 'month_price',
            'trade_no' => Helper::generateOrderNo(),
            'total_amount' => 1000,
            'status' => 0,
        ], $attributes));
        $order->save();
        return $order->fresh();
    }

    protected function createEpayPayment(array $attributes = [], array $config = []): Payment
    {
        $payment = new Payment();
        $payment->forceFill(array_merge([
            'uuid' => Helper::randomChar(8),
            'payment' => 'EPay',
            'name' => 'EPay',
            'config' => array_merge([
                'url' => 'https://pay.example.test',
                'pid' => '1001',
                'key' => 'epay-test-key',
                'type' => 'alipay',
            ], $config),
            'enable' => 1,
        ], $attributes));
        $payment->save();
        return $payment->fresh();
    }

    /** Signs EPay notify params exactly like the gateway (and App\Payments\EPay::notify) does. */
    protected function epaySign(array $params, string $key = 'epay-test-key'): array
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $params['sign'] = md5(stripslashes(urldecode(http_build_query($params))) . $key);
        $params['sign_type'] = 'MD5';
        return $params;
    }

    protected function epayNotifyParams(Order $order, array $overrides = [], ?float $money = null): array
    {
        $amount = $money ?? (($order->total_amount + (int)$order->handling_amount) / 100);
        return array_merge([
            'pid' => '1001',
            'trade_no' => 'GW' . $order->trade_no,
            'out_trade_no' => $order->trade_no,
            'type' => 'alipay',
            'name' => $order->trade_no,
            'money' => number_format($amount, 2, '.', ''),
            'trade_status' => 'TRADE_SUCCESS',
        ], $overrides);
    }

    protected function notify(Payment $payment, array $params, ?string $method = null)
    {
        $method = $method ?? $payment->payment;
        return $this->post("/api/v1/guest/payment/notify/{$method}/{$payment->uuid}", $params);
    }
}
