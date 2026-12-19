<?php

namespace Tests\Feature\Finance;

use App\Console\Commands\CheckCommission;
use App\Ext\Finance\BalanceLedger;
use App\Models\BalanceLog;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\Event;

class BalanceLedgerTest extends FinanceTestCase
{
    public function testDepositOpenRecordsDepositAndBonus()
    {
        config(['v2board.deposit_bounus' => ['10:1', '50:8']]);
        $user = $this->createUser(['balance' => 200]);
        $order = $this->createOrder($user, ['period' => 'deposit', 'type' => 9, 'total_amount' => 6000, 'status' => 1]);
        (new OrderService($order))->open();

        $this->assertSame(200 + 6000 + 800, (int)$user->fresh()->balance);
        $rows = $this->ledger($user);
        $this->assertCount(2, $rows);
        $this->assertSame(['deposit', 6000, 6200, 'order', (string)$order->id], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after, $rows[0]->ref_type, $rows[0]->ref_id]);
        $this->assertSame(['deposit_bonus', 800, 7000], [$rows[1]->reason, $rows[1]->delta, $rows[1]->balance_after]);
    }

    public function testDepositWithoutBonusRecordsOneRow()
    {
        config(['v2board.deposit_bounus' => []]);
        $user = $this->createUser(['balance' => 0]);
        $order = $this->createOrder($user, ['period' => 'deposit', 'type' => 9, 'total_amount' => 500, 'status' => 1]);
        (new OrderService($order))->open();
        $this->assertSame(['deposit'], $this->ledger($user)->pluck('reason')->all());
    }

    public function testDepositAlreadyOpenedIsNotRecordedTwice()
    {
        $user = $this->createUser(['balance' => 0]);
        $order = $this->createOrder($user, ['period' => 'deposit', 'type' => 9, 'total_amount' => 500, 'status' => 3]);
        (new OrderService($order))->open(); // status guard fails -> rollback
        $this->assertSame(0, (int)$user->fresh()->balance);
        $this->assertCount(0, $this->ledger($user));
    }

    public function testOrderPaidWithBalanceAndCancelRefund()
    {
        $plan = $this->createPlan(['month_price' => 1000]);
        $user = $this->createUser(['balance' => 300]);
        $res = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price'], $this->asUser($user));
        $res->assertOk();
        $order = Order::where('trade_no', $res->json('data'))->first();
        $this->assertSame(300, (int)$order->balance_amount);
        $rows = $this->ledger($user);
        $this->assertCount(1, $rows);
        $this->assertSame(['order_pay', -300, 0, (string)$order->id], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after, $rows[0]->ref_id]);

        $this->postJson('/api/v1/user/order/cancel', ['trade_no' => $order->trade_no], $this->asUser($user))->assertOk();
        $rows = $this->ledger($user);
        $this->assertCount(2, $rows);
        $this->assertSame(['order_cancel_refund', 300, 300], [$rows[1]->reason, $rows[1]->delta, $rows[1]->balance_after]);
    }

    public function testOrderPaidFullyWithBalance()
    {
        $plan = $this->createPlan(['month_price' => 1000]);
        $user = $this->createUser(['balance' => 5000]);
        $res = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price'], $this->asUser($user));
        $res->assertOk();
        $row = $this->ledger($user)->first();
        $this->assertSame([-1000, 4000], [$row->delta, $row->balance_after]);
    }

    public function testCancelWithoutBalanceRecordsNothing()
    {
        $user = $this->createUser(['balance' => 0]);
        $order = $this->createOrder($user, ['status' => 0]);
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertCount(0, $this->ledger($user));
    }

    public function testSurplusRefundOnPlanChange()
    {
        $plan = $this->createPlan();
        $user = $this->createUser(['balance' => 100]);
        $order = $this->createOrder($user, ['plan_id' => $plan->id, 'type' => 3, 'status' => 1, 'total_amount' => 0, 'refund_amount' => 250]);
        (new OrderService($order))->open();
        $rows = $this->ledger($user);
        $this->assertCount(1, $rows);
        $this->assertSame(['surplus_refund', 250, 350], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after]);
    }

    public function testCommissionTransfer()
    {
        $user = $this->createUser(['balance' => 10, 'commission_balance' => 900]);
        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 400], $this->asUser($user))->assertOk();
        $rows = $this->ledger($user);
        $this->assertCount(1, $rows);
        $this->assertSame(['commission_transfer', 400, 410, 'order'], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after, $rows[0]->ref_type]);
    }

    public function testAdminBalanceAdjustment()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['balance' => 1000]);
        $payload = [
            'id' => $user->id, 'email' => $user->email, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'transfer_enable' => 0, 'u' => 0, 'd' => 0, 'balance' => 1500, 'commission_balance' => 0,
        ];
        $this->postJson($this->adminApi('/user/update'), $payload, $this->asUser($admin))->assertOk();
        $rows = $this->ledger($user);
        $this->assertCount(1, $rows);
        $this->assertSame(['admin_adjust', 500, 1500, $admin->id, 'user'], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after, $rows[0]->operator_id, $rows[0]->ref_type]);

        // saving again without a balance change records nothing
        $this->postJson($this->adminApi('/user/update'), $payload, $this->asUser($admin))->assertOk();
        $this->assertCount(1, $this->ledger($user));

        $payload['balance'] = 200;
        $this->postJson($this->adminApi('/user/update'), $payload, $this->asUser($admin))->assertOk();
        $this->assertSame([500, -1300], $this->ledger($user)->pluck('delta')->all());
    }

    public function testCommissionIncomeWhenWithdrawClosed()
    {
        config(['v2board.withdraw_close_enable' => 1, 'v2board.commission_distribution_enable' => 0]);
        $inviter = $this->createUser(['balance' => 0]);
        $user = $this->createUser(['invite_user_id' => $inviter->id]);
        $order = $this->createOrder($user, ['invite_user_id' => $inviter->id, 'commission_balance' => 120, 'commission_status' => 1]);
        $this->assertTrue((new CheckCommission())->payHandle($inviter->id, $order));
        $rows = $this->ledger($inviter);
        $this->assertCount(1, $rows);
        $this->assertSame(['commission_income', 120, 120], [$rows[0]->reason, $rows[0]->delta, $rows[0]->balance_after]);
    }

    public function testEventFromOtherFeatureIsRecorded()
    {
        $user = $this->createUser(['balance' => 777]);
        Event::dispatch('ext.balance.changed', [[
            'user_id' => $user->id, 'delta' => -23, 'reason' => 'bulk_adjust', 'ref_type' => 'batch', 'ref_id' => 'b-1', 'operator_id' => 5,
        ]]);
        $row = $this->ledger($user)->first();
        $this->assertSame(['bulk_adjust', -23, 777, 5, 'b-1'], [$row->reason, $row->delta, $row->balance_after, $row->operator_id, $row->ref_id]);
    }

    public function testInvalidEventPayloadsAreIgnoredOrNormalised()
    {
        $user = $this->createUser(['balance' => 5]);
        Event::dispatch('ext.balance.changed', [['user_id' => $user->id, 'delta' => 0, 'reason' => 'x']]);
        Event::dispatch('ext.balance.changed', [['delta' => 10]]);
        Event::dispatch('ext.balance.changed', ['not-an-array']);
        $this->assertCount(0, $this->ledger($user));
        Event::dispatch('ext.balance.changed', [['user_id' => $user->id, 'delta' => 10, 'reason' => 'DROP TABLE;', 'balance_after' => 15, 'remark' => str_repeat('a', 400)]]);
        $row = $this->ledger($user)->first();
        $this->assertSame('other', $row->reason);
        $this->assertSame(255, mb_strlen($row->remark));
    }

    public function testLedgerRollsBackWithTransaction()
    {
        $user = $this->createUser();
        \DB::beginTransaction();
        BalanceLedger::changed($user->id, 100, 'other');
        \DB::rollBack();
        $this->assertCount(0, $this->ledger($user));
    }

    public function testUserLedgerAndDepositInfo()
    {
        config(['v2board.deposit_bounus' => ['100:10', '10:1']]);
        $user = $this->createUser(['balance' => 300]);
        $other = $this->createUser();
        $order = $this->createOrder($user);
        BalanceLedger::changed($user->id, 100, 'deposit', 'order', $order->id);
        BalanceLedger::changed($user->id, -50, 'order_pay', 'order', $order->id);
        BalanceLedger::changed($other->id, 999, 'deposit');

        $res = $this->getJson('/api/v1/user/ext/finance/ledger', $this->asUser($user));
        $res->assertOk();
        $this->assertSame(2, $res->json('total'));
        $this->assertSame([-50, 100], array_column($res->json('data'), 'delta'));
        $this->assertSame($order->trade_no, $res->json('data.0.trade_no'));
        $this->assertSame('余额支付订单', $res->json('data.0.reason_label'));
        $this->assertArrayNotHasKey('operator_id', $res->json('data.0'));

        $info = $this->getJson('/api/v1/user/ext/finance/deposit/info', $this->asUser($user))->assertOk();
        $this->assertSame(300, $info->json('data.balance'));
        $this->assertSame([['amount' => 1000, 'bonus' => 100], ['amount' => 10000, 'bonus' => 1000]], $info->json('data.tiers'));

        $this->getJson('/api/v1/user/ext/finance/deposit/bonus?amount=15000', $this->asUser($user))
            ->assertOk()->assertJsonPath('data.bonus', 1000)->assertJsonPath('data.get_amount', 16000);
        $this->getJson('/api/v1/user/ext/finance/ledger')->assertStatus(403);
    }

    public function testAdminLedgerFetch()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['balance' => 10]);
        BalanceLedger::changed($user->id, 10, 'admin_adjust', 'user', $user->id, $admin->id);
        BalanceLedger::changed($this->createUser()->id, 5, 'deposit');

        $res = $this->getJson($this->adminApi('/ext/finance/ledger/fetch?user_id=' . $user->id), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->assertSame($admin->email, $res->json('data.0.operator_email'));
        $this->assertSame($user->email, $res->json('user.email'));
        $res = $this->getJson($this->adminApi('/ext/finance/ledger/fetch?email=' . urlencode($user->email)), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->getJson($this->adminApi('/ext/finance/ledger/fetch?user_id=999999'), $this->asUser($admin))->assertStatus(500);
        $this->getJson($this->adminApi('/ext/finance/ledger/fetch?reason=deposit'), $this->asUser($admin))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->adminApi('/ext/finance/ledger/fetch'), $this->asUser($user))->assertStatus(403);
    }
}
