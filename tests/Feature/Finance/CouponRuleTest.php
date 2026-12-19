<?php

namespace Tests\Feature\Finance;

use App\Models\Coupon;
use App\Models\CouponRule;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;

class CouponRuleTest extends FinanceTestCase
{
    private function coupon(array $attributes = []): Coupon
    {
        $coupon = new Coupon();
        $coupon->code = 'C' . strtoupper(uniqid());
        $coupon->name = 'test';
        $coupon->type = 1; // fixed amount
        $coupon->value = 200;
        $coupon->show = 1;
        $coupon->started_at = time() - 60;
        $coupon->ended_at = time() + 86400;
        foreach ($attributes as $k => $v) $coupon->{$k} = $v;
        $coupon->save();
        return $coupon->fresh();
    }

    private function rule(Coupon $coupon, array $values): void
    {
        CouponRule::updateOrCreate(['coupon_id' => $coupon->id], array_merge(['new_user_only' => 0, 'first_order_only' => 0, 'allow_vip_stack' => 1, 'payment_ids' => null], $values));
    }

    private function save(User $user, $plan, Coupon $coupon, string $period = 'month_price')
    {
        return $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => $period, 'coupon_code' => $coupon->code], $this->asUser($user));
    }

    public function testCouponWithoutRuleBehavesAsBefore()
    {
        $plan = $this->createPlan();
        $coupon = $this->coupon();
        $user = $this->createUser(['discount' => 10]);
        $this->createOrder($user, ['total_amount' => 500]);
        $res = $this->save($user, $plan, $coupon)->assertOk();
        $order = Order::where('trade_no', $res->json('data'))->first();
        // 200 coupon + 10% VIP of 1000 -> discount_amount mixes both
        $this->assertSame(300, (int)$order->discount_amount);
        $this->assertSame(200, CouponUsage::where('trade_no', $order->trade_no)->value('discount_amount'));
    }

    public function testNewUserOnly()
    {
        $plan = $this->createPlan();
        $coupon = $this->coupon();
        $this->rule($coupon, ['new_user_only' => 1]);

        $old = $this->createUser();
        $this->createOrder($old, ['total_amount' => 500, 'status' => 3]);
        $this->save($old, $plan, $coupon)->assertStatus(500)->assertJsonPath('message', '仅限新用户（无已支付订单）使用该优惠券');
        $this->postJson('/api/v1/user/coupon/check', ['code' => $coupon->code, 'plan_id' => $plan->id], $this->asUser($old))->assertStatus(500);

        // cancelled orders, unpaid orders and top-ups do not count as paid orders
        $new = $this->createUser();
        $this->createOrder($new, ['status' => 2]);
        $this->createOrder($new, ['status' => 3, 'period' => 'deposit', 'type' => 9]);
        $this->postJson('/api/v1/user/coupon/check', ['code' => $coupon->code, 'plan_id' => $plan->id], $this->asUser($new))->assertOk();
        $this->save($new, $plan, $coupon)->assertOk();
    }

    public function testFirstOrderOnly()
    {
        $plan = $this->createPlan();
        $coupon = $this->coupon();
        $this->rule($coupon, ['first_order_only' => 1]);

        $renewing = $this->createUser(['plan_id' => $plan->id, 'expired_at' => time() + 86400]);
        $this->save($renewing, $plan, $coupon)->assertStatus(500)->assertJsonPath('message', '该优惠券仅限新购订阅使用，不能用于续费、变更或重置流量');

        $expired = $this->createUser(['plan_id' => $plan->id, 'expired_at' => time() - 86400]);
        $this->save($expired, $plan, $coupon)->assertOk(); // buying again after expiry is a new purchase
        $fresh = $this->createUser();
        $this->save($fresh, $plan, $coupon)->assertOk();
    }

    public function testVipStacking()
    {
        $plan = $this->createPlan();
        $coupon = $this->coupon();
        $this->rule($coupon, ['allow_vip_stack' => 0]);
        $vip = $this->createUser(['discount' => 20]);
        $this->save($vip, $plan, $coupon)->assertStatus(500)->assertJsonPath('message', '该优惠券不能与您的会员折扣同时使用');
        $plain = $this->createUser(['discount' => 0]);
        $this->save($plain, $plan, $coupon)->assertOk();
    }

    public function testPaymentMethodRestrictionAtCheckout()
    {
        $plan = $this->createPlan();
        $allowed = $this->createPayment(['name' => '支付宝']);
        $other = $this->createPayment(['name' => '微信']);
        $coupon = $this->coupon();
        $this->rule($coupon, ['payment_ids' => [$allowed->id]]);
        $user = $this->createUser();
        $tradeNo = $this->save($user, $plan, $coupon)->assertOk()->json('data');

        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $tradeNo, 'method' => $other->id], $this->asUser($user))
            ->assertStatus(500)->assertJsonPath('message', '该优惠券仅限以下支付方式：支付宝');
        $this->assertNull(Order::where('trade_no', $tradeNo)->value('payment_id'));
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $tradeNo, 'method' => $allowed->id], $this->asUser($user))
            ->assertOk()->assertJsonPath('type', 1);

        // orders without that coupon are not restricted
        $user2 = $this->createUser();
        $tradeNo2 = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price'], $this->asUser($user2))->json('data');
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $tradeNo2, 'method' => $other->id], $this->asUser($user2))->assertOk();
    }

    public function testAdminRuleSaveSummaryAndOrders()
    {
        $admin = $this->createAdmin();
        $h = $this->asUser($admin);
        $pay = $this->createPayment();
        $coupon = $this->coupon(['type' => 2, 'value' => 50]); // 50 %
        $plan = $this->createPlan(['month_price' => 1000]);

        $this->postJson($this->adminApi('/ext/finance/coupon/rule/save'), ['coupon_id' => $coupon->id, 'new_user_only' => 1, 'payment_ids' => [$pay->id]], $h)
            ->assertOk()->assertJsonPath('data.new_user_only', 1)->assertJsonPath('data.payment_ids', [$pay->id])->assertJsonPath('data.allow_vip_stack', 1);
        $this->postJson($this->adminApi('/ext/finance/coupon/rule/save'), ['coupon_id' => $coupon->id, 'payment_ids' => [999999]], $h)->assertStatus(500);
        $this->postJson($this->adminApi('/ext/finance/coupon/rule/save'), ['coupon_id' => 999999], $h)->assertStatus(500);

        $u1 = $this->createUser(['discount' => 10]);
        $u2 = $this->createUser();
        $t1 = $this->save($u1, $plan, $coupon)->assertOk()->json('data');
        $t2 = $this->save($u2, $plan, $coupon)->assertOk()->json('data');
        Order::where('trade_no', $t1)->update(['status' => 3]);
        Order::where('trade_no', $t2)->update(['status' => 2]); // cancelled: not counted
        // a legacy order (before the usage table) falls back to discount_amount
        $this->createOrder($u2, ['coupon_id' => $coupon->id, 'discount_amount' => 300, 'total_amount' => 700]);

        $summary = $this->getJson($this->adminApi('/ext/finance/coupon/summary?ids[]=' . $coupon->id), $h)->assertOk()->json('data.0');
        $this->assertSame(2, $summary['used_count']);
        $this->assertSame(2, $summary['user_count']);
        $this->assertSame(500 + 300, $summary['total_discount']); // coupon part only, not the VIP 10 %
        $this->assertSame(1, $summary['rule']['new_user_only']);

        $orders = $this->getJson($this->adminApi('/ext/finance/coupon/orders?coupon_id=' . $coupon->id), $h)->assertOk();
        $this->assertSame(2, $orders->json('total'));
        $this->assertSame([300, 500], array_column($orders->json('data'), 'coupon_discount'));
        $this->assertSame(3, $this->getJson($this->adminApi('/ext/finance/coupon/orders?all=1&coupon_id=' . $coupon->id), $h)->json('total'));

        // clearing every restriction removes the row
        $this->postJson($this->adminApi('/ext/finance/coupon/rule/save'), ['coupon_id' => $coupon->id, 'new_user_only' => 0, 'allow_vip_stack' => 1], $h)->assertOk()->assertJsonPath('data', null);
        $this->assertNull(CouponRule::find($coupon->id));
        $this->getJson($this->adminApi('/ext/finance/coupon/summary'), $this->asUser($u1))->assertStatus(403);
    }
}
