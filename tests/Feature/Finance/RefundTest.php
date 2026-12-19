<?php

namespace Tests\Feature\Finance;

use App\Ext\Finance\BalanceLedger;
use App\Ext\Finance\RefundException;
use App\Ext\Finance\RefundService;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderRefund;
use Illuminate\Support\Facades\Event;

class RefundTest extends FinanceTestCase
{
    private function refund(Order $order, int $amount, string $method = 'balance', bool $revoke = false)
    {
        return (new RefundService())->refund($order->trade_no, $amount, $method, $revoke, 1, 'test');
    }

    private function assertRefused(callable $fn, string $contains)
    {
        try {
            $fn();
            $this->fail('refund was not refused');
        } catch (RefundException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    public function testPartialRefundToBalanceAndDoubleRefundGuard()
    {
        $user = $this->createUser(['balance' => 0]);
        $order = $this->createOrder($user, ['total_amount' => 1000, 'balance_amount' => 200]);
        $this->assertSame(1200, RefundService::paidAmount($order));

        $r = $this->refund($order, 500);
        $this->assertSame(500, $r->amount);
        $this->assertSame(500, (int)$user->fresh()->balance);
        $this->assertSame(500, (int)$order->fresh()->refunded_total);
        $ledger = $this->ledger($user);
        $this->assertSame(['refund', 500, 500, (string)$order->id, 1], [$ledger[0]->reason, $ledger[0]->delta, $ledger[0]->balance_after, $ledger[0]->ref_id, $ledger[0]->operator_id]);

        $this->assertRefused(function () use ($order) { $this->refund($order, 701); }, '最多可退 7.00');
        $this->refund($order, 700, 'original');
        $this->assertSame(1200, (int)$order->fresh()->refunded_total);
        $this->assertSame(500, (int)$user->fresh()->balance); // original: record only
        $this->assertRefused(function () use ($order) { $this->refund($order, 1); }, '已全额退款');
        $this->assertSame(2, OrderRefund::where('order_id', $order->id)->count());
    }

    public function testConditionalUpdateGuardsAgainstConcurrentRefund()
    {
        $user = $this->createUser();
        $order = $this->createOrder($user, ['total_amount' => 1000]);
        // another request refunded in the meantime: the stale paid amount must not allow more
        Order::where('id', $order->id)->update(['refunded_total' => 900]);
        $this->assertRefused(function () use ($order) { $this->refund($order, 200); }, '最多可退 1.00');
        $this->assertSame(0, (int)$user->fresh()->balance);
        $this->assertSame(0, OrderRefund::count());
    }

    public function testRefusesInvalidOrdersAndInput()
    {
        $user = $this->createUser();
        $pending = $this->createOrder($user, ['status' => 0]);
        $this->assertRefused(function () use ($pending) { $this->refund($pending, 100); }, '已完成');
        $free = $this->createOrder($user, ['total_amount' => 0, 'status' => 3]);
        $this->assertRefused(function () use ($free) { $this->refund($free, 1); }, '没有实际支付');
        $ok = $this->createOrder($user);
        $this->assertRefused(function () use ($ok) { $this->refund($ok, 0); }, '大于 0');
        $this->assertRefused(function () use ($ok) { $this->refund($ok, 10, 'gateway'); }, '退款方式');
        $this->assertRefused(function () { (new RefundService())->refund('nope', 1, 'balance'); }, '不存在');
    }

    public function testUnpaidCommissionIsReducedProportionally()
    {
        $inviter = $this->createUser();
        $user = $this->createUser(['invite_user_id' => $inviter->id]);
        $order = $this->createOrder($user, ['total_amount' => 1000, 'invite_user_id' => $inviter->id, 'commission_balance' => 99, 'commission_status' => 0]);
        $this->assertSame(33, $this->refund($order, 333)->commission_reduced);
        $this->assertSame(66, (int)$order->fresh()->commission_balance);
        $this->assertSame(33, $this->refund($order, 333)->commission_reduced);
        $this->assertSame(33, $this->refund($order, 334)->commission_reduced);
        $this->assertSame(0, (int)$order->fresh()->commission_balance);
        $this->assertSame(0, (int)$inviter->fresh()->commission_balance);
    }

    public function testPaidCommissionIsClawedBackNeverBelowZero()
    {
        config(['v2board.withdraw_close_enable' => 0]);
        $a = $this->createUser(['commission_balance' => 100]);
        $b = $this->createUser(['commission_balance' => 10]);
        $user = $this->createUser(['invite_user_id' => $a->id]);
        $order = $this->createOrder($user, ['total_amount' => 1000, 'invite_user_id' => $a->id, 'commission_balance' => 100, 'commission_status' => 2, 'actual_commission_balance' => 100]);
        CommissionLog::create(['invite_user_id' => $a->id, 'user_id' => $user->id, 'trade_no' => $order->trade_no, 'order_amount' => 1000, 'get_amount' => 60]);
        CommissionLog::create(['invite_user_id' => $b->id, 'user_id' => $user->id, 'trade_no' => $order->trade_no, 'order_amount' => 1000, 'get_amount' => 40]);

        $r = $this->refund($order, 500, 'original');
        $this->assertSame(50, $r->commission_target);
        $this->assertSame(40, $r->commission_clawback);
        $this->assertSame(70, (int)$a->fresh()->commission_balance);
        $this->assertSame(0, (int)$b->fresh()->commission_balance);
        $detail = collect($r->clawback_detail)->keyBy('invite_user_id');
        $this->assertSame(['target' => 30, 'clawed' => 30, 'shortfall' => 0], array_intersect_key($detail[$a->id], array_flip(['target', 'clawed', 'shortfall'])));
        $this->assertSame(['target' => 20, 'clawed' => 10, 'shortfall' => 10], array_intersect_key($detail[$b->id], array_flip(['target', 'clawed', 'shortfall'])));
        $this->assertSame(100, (int)$order->fresh()->commission_balance); // paid commission: order row untouched

        $b->commission_balance = 50;
        $b->save();
        $r2 = $this->refund($order, 500, 'original');
        // second half: shortfall of the first refund is not retried
        $this->assertSame(50, $r2->commission_target);
        $this->assertSame(40, (int)$a->fresh()->commission_balance);
        $this->assertSame(30, (int)$b->fresh()->commission_balance);
    }

    public function testPaidCommissionToBalanceIsClawedFromBalanceWithLedger()
    {
        config(['v2board.withdraw_close_enable' => 1]);
        $a = $this->createUser(['balance' => 15, 'commission_balance' => 500]);
        $user = $this->createUser(['invite_user_id' => $a->id]);
        $order = $this->createOrder($user, ['total_amount' => 1000, 'invite_user_id' => $a->id, 'commission_balance' => 100, 'commission_status' => 2]);
        CommissionLog::create(['invite_user_id' => $a->id, 'user_id' => $user->id, 'trade_no' => $order->trade_no, 'order_amount' => 1000, 'get_amount' => 100]);
        $r = $this->refund($order, 1000, 'original');
        $this->assertSame(15, $r->commission_clawback);
        $this->assertSame(0, (int)$a->fresh()->balance);
        $this->assertSame(500, (int)$a->fresh()->commission_balance);
        $row = $this->ledger($a)->first();
        $this->assertSame(['commission_clawback', -15, 0], [$row->reason, $row->delta, $row->balance_after]);
    }

    public function testInvalidCommissionIsLeftAlone()
    {
        $a = $this->createUser(['commission_balance' => 100]);
        $user = $this->createUser();
        $order = $this->createOrder($user, ['invite_user_id' => $a->id, 'commission_balance' => 100, 'commission_status' => 3]);
        $r = $this->refund($order, 1000, 'original');
        $this->assertSame([0, 0], [$r->commission_reduced, $r->commission_clawback]);
        $this->assertSame(100, (int)$a->fresh()->commission_balance);
    }

    public function testDepositRefundDeductsAmountAndBonusShare()
    {
        $user = $this->createUser(['balance' => 0]);
        $order = $this->createOrder($user, ['period' => 'deposit', 'type' => 9, 'total_amount' => 1000, 'status' => 3]);
        $user->balance = 1100;
        $user->save();
        BalanceLedger::changed($user->id, 1000, 'deposit', 'order', $order->id, null, 1000);
        BalanceLedger::changed($user->id, 100, 'deposit_bonus', 'order', $order->id, null, 1100);

        $this->assertRefused(function () use ($order) { $this->refund($order, 100, 'balance'); }, '原路退回');
        $r = $this->refund($order, 500, 'original');
        $this->assertSame(550, $r->balance_deducted);
        $this->assertSame(550, (int)$user->fresh()->balance);
        $last = $this->ledger($user)->last();
        $this->assertSame(['refund_deduct', -550, 550], [$last->reason, $last->delta, $last->balance_after]);

        $user->balance = 100;
        $user->save();
        $this->assertRefused(function () use ($order) { $this->refund($order, 500, 'original'); }, '余额不足');
        $this->assertSame(500, (int)$order->fresh()->refunded_total); // rolled back
        $user->balance = 1000;
        $user->save();
        $this->assertSame(550, $this->refund($order, 500, 'original')->balance_deducted);
    }

    public function testRevokePlanExpiresNewPurchaseNow()
    {
        $plan = $this->createPlan();
        $user = $this->createUser(['plan_id' => $plan->id, 'expired_at' => time() + 30 * 86400]);
        $order = $this->createOrder($user, ['plan_id' => $plan->id, 'type' => 1]);
        $r = $this->refund($order, 1000, 'original', true);
        $this->assertSame(1, $r->plan_revoked);
        $this->assertLessThanOrEqual(time(), (int)$user->fresh()->expired_at);
    }

    public function testRevokePlanRollsBackRenewal()
    {
        $plan = $this->createPlan();
        $expire = strtotime('+2 month');
        $user = $this->createUser(['plan_id' => $plan->id, 'expired_at' => $expire]);
        $order = $this->createOrder($user, ['plan_id' => $plan->id, 'type' => 2, 'period' => 'month_price']);
        $this->assertSame(1, $this->refund($order, 100, 'original', true)->plan_revoked);
        $this->assertSame(strtotime('-1 month', $expire), (int)$user->fresh()->expired_at);
    }

    public function testRevokePlanSkippedWhenUserChangedPlanOrUnchecked()
    {
        $plan = $this->createPlan();
        $other = $this->createPlan();
        $expire = time() + 86400;
        $user = $this->createUser(['plan_id' => $other->id, 'expired_at' => $expire]);
        $order = $this->createOrder($user, ['plan_id' => $plan->id]);
        $this->assertSame(0, $this->refund($order, 100, 'original', true)->plan_revoked);
        $user2 = $this->createUser(['plan_id' => $plan->id, 'expired_at' => $expire]);
        $order2 = $this->createOrder($user2, ['plan_id' => $plan->id]);
        $this->assertSame(0, $this->refund($order2, 100, 'original', false)->plan_revoked);
        $this->assertSame($expire, (int)$user->fresh()->expired_at);
        $this->assertSame($expire, (int)$user2->fresh()->expired_at);
    }

    public function testRefundEventIsFired()
    {
        $events = [];
        Event::listen('ext.order.refunded', function ($payload) use (&$events) { $events[] = $payload; });
        $user = $this->createUser();
        $order = $this->createOrder($user);
        $this->refund($order, 300);
        $this->assertSame([['order_id' => $order->id, 'user_id' => $user->id, 'amount' => 300, 'method' => 'balance']], $events);
    }

    public function testAdminEndpoints()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $order = $this->createOrder($user, ['total_amount' => 1000, 'handling_amount' => 50]);
        $h = $this->asUser($admin);

        $info = $this->getJson($this->adminApi('/ext/finance/refund/order?trade_no=' . $order->trade_no), $h)->assertOk();
        $this->assertSame(1050, $info->json('data.paid_amount'));
        $this->assertSame(1050, $info->json('data.refundable'));
        $this->assertNull($info->json('data.block_reason'));
        $this->assertSame(['balance', 'original'], $info->json('data.methods'));

        $this->postJson($this->adminApi('/ext/finance/refund/create'), ['trade_no' => $order->trade_no, 'amount' => 2000, 'method' => 'balance'], $h)->assertStatus(500);
        $this->postJson($this->adminApi('/ext/finance/refund/create'), ['trade_no' => $order->trade_no, 'amount' => 50, 'method' => 'wire'], $h)->assertStatus(422);
        $res = $this->postJson($this->adminApi('/ext/finance/refund/create'), ['trade_no' => $order->trade_no, 'amount' => 400, 'method' => 'balance', 'revoke_plan' => 0, 'remark' => '用户申请'], $h)->assertOk();
        $this->assertSame($admin->email, $res->json('data.operator_email'));
        $this->assertSame(400, (int)$user->fresh()->balance);

        $info = $this->getJson($this->adminApi('/ext/finance/refund/order?trade_no=' . $order->trade_no), $h)->assertOk();
        $this->assertSame(400, $info->json('data.refunded_total'));
        $this->assertCount(1, $info->json('data.refunds'));
        $list = $this->getJson($this->adminApi('/ext/finance/refund/fetch?user_id=' . $user->id), $h)->assertOk();
        $this->assertSame(1, $list->json('total'));

        // the order list of the core admin UI now carries refunded_total too
        $this->getJson($this->adminApi('/order/fetch'), $h)->assertOk()->assertJsonPath('data.0.refunded_total', 400);

        $this->postJson($this->adminApi('/ext/finance/refund/create'), ['trade_no' => $order->trade_no, 'amount' => 1, 'method' => 'balance'], $this->asUser($user))->assertStatus(403);
    }
}
