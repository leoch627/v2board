<?php

namespace Tests\Feature\Finance;

use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Utils\Helper;
use Tests\DatabaseTestCase;

abstract class FinanceTestCase extends DatabaseTestCase
{
    protected function adminApi(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }

    protected function createPlan(array $attributes = []): Plan
    {
        $plan = new Plan();
        $plan->group_id = 1;
        $plan->transfer_enable = 100;
        $plan->name = 'Plan ' . uniqid();
        $plan->show = 1;
        $plan->renew = 1;
        $plan->month_price = 1000;
        foreach ($attributes as $k => $v) $plan->{$k} = $v;
        $plan->save();
        return $plan->fresh();
    }

    protected function createOrder(User $user, array $attributes = []): Order
    {
        $order = new Order();
        $order->user_id = $user->id;
        $order->plan_id = 0;
        $order->type = 1;
        $order->period = 'month_price';
        $order->trade_no = Helper::generateOrderNo();
        $order->total_amount = 1000;
        $order->status = 3;
        $order->paid_at = time();
        foreach ($attributes as $k => $v) $order->{$k} = $v;
        $order->save();
        return $order->fresh();
    }

    protected function createPayment(array $attributes = []): Payment
    {
        $payment = new Payment();
        $payment->uuid = Helper::randomChar(32);
        $payment->payment = 'EPay';
        $payment->name = 'Pay ' . uniqid();
        $payment->config = ['url' => 'https://pay.invalid', 'pid' => '1', 'key' => 'k'];
        $payment->enable = 1;
        foreach ($attributes as $k => $v) $payment->{$k} = $v;
        $payment->save();
        return $payment->fresh();
    }

    protected function ledger(User $user)
    {
        return BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
    }
}
