<?php

namespace Tests\Feature\Core;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;

/** Invite commission: setInvite rules, check:commission auto check / pay, multi-level, transfer. */
class CommissionTest extends CoreTestCase
{
    private function placeOrder(User $user, array $input): Order
    {
        $response = $this->postJson('/api/v1/user/order/save', $input, $this->asUser($user));
        $response->assertOk();
        return Order::where('trade_no', $response->json('data'))->firstOrFail();
    }

    private function invitee(User $inviter, array $attributes = []): User
    {
        return $this->createUser(array_merge(['invite_user_id' => $inviter->id], $attributes));
    }

    /** Order with commission computed by setInvite, without going through the API. */
    private function orderWithInvite(User $user, int $total = 1000): Order
    {
        $order = new Order();
        $order->user_id = $user->id;
        $order->total_amount = $total;
        (new OrderService($order))->setInvite($user);
        return $order;
    }

    private function makeOld(Order $order): void
    {
        DB::table('v2_order')->where('id', $order->id)->update(['updated_at' => strtotime('-4 day')]);
    }

    public function testFirstOrderEarnsSystemCommission()
    {
        $plan = $this->createPlan(['month_price' => 2000]);
        $inviter = $this->createUser();
        $user = $this->invitee($inviter);

        $order = $this->placeOrder($user, ['plan_id' => $plan->id, 'period' => 'month_price']);
        $this->assertSame($inviter->id, (int)$order->invite_user_id);
        $this->assertSame(200, (int)$order->commission_balance); // 10% default
        $this->assertSame(0, (int)$order->commission_status);
    }

    public function testFirstTimeOnlyByDefault()
    {
        $inviter = $this->createUser();
        $user = $this->invitee($inviter);
        $this->createOrder($user, ['status' => 3]); // already has a valid order

        $this->assertSame(0, (int)$this->orderWithInvite($user)->commission_balance);

        config(['v2board.commission_first_time_enable' => 0]);
        $this->assertSame(100, (int)$this->orderWithInvite($user)->commission_balance);
    }

    public function testCancelledOrdersDoNotCountAsValid()
    {
        $inviter = $this->createUser();
        $user = $this->invitee($inviter);
        $this->createOrder($user, ['status' => 2]);
        $this->createOrder($user, ['status' => 0]);
        $this->assertSame(100, (int)$this->orderWithInvite($user)->commission_balance);
    }

    public function testInviterCommissionTypes()
    {
        // 1: every order (periodic)
        $periodic = $this->createUser(['commission_type' => 1]);
        $user = $this->invitee($periodic);
        $this->createOrder($user, ['status' => 3]);
        $this->assertSame(100, (int)$this->orderWithInvite($user)->commission_balance);

        // 2: first order only, even when the system setting is off
        config(['v2board.commission_first_time_enable' => 0]);
        $oneTime = $this->createUser(['commission_type' => 2]);
        $user = $this->invitee($oneTime);
        $this->assertSame(100, (int)$this->orderWithInvite($user)->commission_balance);
        $this->createOrder($user, ['status' => 3]);
        $this->assertSame(0, (int)$this->orderWithInvite($user)->commission_balance);
    }

    public function testInviterRateOverridesSystemRate()
    {
        $inviter = $this->createUser(['commission_rate' => 25]);
        $user = $this->invitee($inviter);
        $this->assertSame(250, (int)$this->orderWithInvite($user)->commission_balance);
    }

    public function testFreeOrdersAndUninvitedUsersEarnNothing()
    {
        $inviter = $this->createUser();
        $user = $this->invitee($inviter);
        $order = $this->orderWithInvite($user, 0);
        $this->assertNull($order->invite_user_id);
        $this->assertNull($order->commission_balance);

        $loner = $this->createUser();
        $order = $this->orderWithInvite($loner);
        $this->assertNull($order->invite_user_id);
        $this->assertNull($order->commission_balance);
    }

    public function testAutoCheckConfirmsCompletedOrdersAfterThreeDays()
    {
        $inviter = $this->createUser();
        $user = $this->invitee($inviter);
        $old = $this->createOrder($user, ['status' => 3, 'invite_user_id' => $inviter->id, 'commission_balance' => 100]);
        $credited = $this->createOrder($user, ['status' => 4, 'invite_user_id' => $inviter->id, 'commission_balance' => 100]);
        $recent = $this->createOrder($user, ['status' => 3, 'invite_user_id' => $inviter->id, 'commission_balance' => 100]);
        $unpaid = $this->createOrder($user, ['status' => 0, 'invite_user_id' => $inviter->id, 'commission_balance' => 100]);
        $this->makeOld($old);
        $this->makeOld($credited);
        $this->makeOld($unpaid);

        $this->artisan('check:commission')->assertExitCode(0);

        $this->assertSame(2, (int)$old->fresh()->commission_status);      // checked and paid
        $this->assertSame(2, (int)$credited->fresh()->commission_status);
        $this->assertSame(0, (int)$recent->fresh()->commission_status);   // still in the 3 day window
        $this->assertSame(0, (int)$unpaid->fresh()->commission_status);
        $this->assertSame(200, (int)$inviter->fresh()->commission_balance);
        $this->assertSame(2, CommissionLog::where('invite_user_id', $inviter->id)->count());
    }

    public function testAutoCheckCanBeDisabled()
    {
        config(['v2board.commission_auto_check_enable' => 0]);
        $inviter = $this->createUser();
        $order = $this->createOrder($this->invitee($inviter), ['status' => 3, 'invite_user_id' => $inviter->id, 'commission_balance' => 100]);
        $this->makeOld($order);
        $this->artisan('check:commission');
        $this->assertSame(0, (int)$order->fresh()->commission_status);
        $this->assertSame(0, (int)$inviter->fresh()->commission_balance);
    }

    public function testAutoPayPaysConfirmedCommissionOnce()
    {
        $inviter = $this->createUser(['commission_balance' => 50]);
        $user = $this->invitee($inviter);
        $order = $this->createOrder($user, [
            'status' => 3, 'invite_user_id' => $inviter->id, 'commission_balance' => 150, 'commission_status' => 1, 'total_amount' => 1500,
        ]);

        $this->artisan('check:commission');
        $this->artisan('check:commission');

        $order = $order->fresh();
        $this->assertSame(2, (int)$order->commission_status);
        $this->assertSame(150, (int)$order->actual_commission_balance);
        $this->assertSame(200, (int)$inviter->fresh()->commission_balance);
        $log = CommissionLog::where('trade_no', $order->trade_no)->get();
        $this->assertCount(1, $log);
        $this->assertSame(150, (int)$log[0]->get_amount);
        $this->assertSame(1500, (int)$log[0]->order_amount);
        $this->assertSame($user->id, (int)$log[0]->user_id);
    }

    public function testCommissionGoesToBalanceWhenWithdrawIsClosed()
    {
        config(['v2board.withdraw_close_enable' => 1]);
        $inviter = $this->createUser(['balance' => 10]);
        $this->createOrder($this->invitee($inviter), [
            'status' => 3, 'invite_user_id' => $inviter->id, 'commission_balance' => 150, 'commission_status' => 1,
        ]);
        $this->artisan('check:commission');
        $inviter = $inviter->fresh();
        $this->assertSame(160, (int)$inviter->balance);
        $this->assertSame(0, (int)$inviter->commission_balance);
    }

    public function testMultiLevelDistribution()
    {
        config([
            'v2board.commission_distribution_enable' => 1,
            'v2board.commission_distribution_l1' => 50,
            'v2board.commission_distribution_l2' => 30,
            'v2board.commission_distribution_l3' => 20,
        ]);
        $top = $this->createUser();
        $mid = $this->invitee($top);
        $direct = $this->invitee($mid);
        $buyer = $this->invitee($direct);
        $order = $this->createOrder($buyer, [
            'status' => 3, 'invite_user_id' => $direct->id, 'commission_balance' => 1000, 'commission_status' => 1,
        ]);

        $this->artisan('check:commission');

        $this->assertSame(500, (int)$direct->fresh()->commission_balance);
        $this->assertSame(300, (int)$mid->fresh()->commission_balance);
        $this->assertSame(200, (int)$top->fresh()->commission_balance);
        $this->assertSame(1000, (int)$order->fresh()->actual_commission_balance);
        $this->assertSame(3, CommissionLog::where('trade_no', $order->trade_no)->count());
        $this->assertSame(300, (int)CommissionLog::where('trade_no', $order->trade_no)->where('invite_user_id', $mid->id)->value('get_amount'));
    }

    public function testMultiLevelWithZeroShareStillMovesUpTheChain()
    {
        // a level with a 0% share must not hand the next level's share to the same inviter again
        config([
            'v2board.commission_distribution_enable' => 1,
            'v2board.commission_distribution_l1' => 0,
            'v2board.commission_distribution_l2' => 60,
            'v2board.commission_distribution_l3' => 40,
        ]);
        $top = $this->createUser();
        $mid = $this->invitee($top);
        $direct = $this->invitee($mid);
        $buyer = $this->invitee($direct);
        $order = $this->createOrder($buyer, [
            'status' => 3, 'invite_user_id' => $direct->id, 'commission_balance' => 1000, 'commission_status' => 1,
        ]);

        $this->artisan('check:commission');

        $this->assertSame(0, (int)$direct->fresh()->commission_balance);
        $this->assertSame(600, (int)$mid->fresh()->commission_balance);
        $this->assertSame(400, (int)$top->fresh()->commission_balance);
        $this->assertSame(0, CommissionLog::where('trade_no', $order->trade_no)->where('invite_user_id', $direct->id)->count());
    }

    public function testMultiLevelStopsAtTopOfChain()
    {
        config([
            'v2board.commission_distribution_enable' => 1,
            'v2board.commission_distribution_l1' => 70,
            'v2board.commission_distribution_l2' => 30,
            'v2board.commission_distribution_l3' => 10,
        ]);
        $direct = $this->createUser();
        $buyer = $this->invitee($direct);
        $order = $this->createOrder($buyer, [
            'status' => 3, 'invite_user_id' => $direct->id, 'commission_balance' => 1000, 'commission_status' => 1,
        ]);
        $this->artisan('check:commission');
        $this->assertSame(700, (int)$direct->fresh()->commission_balance);
        $this->assertSame(1, CommissionLog::where('trade_no', $order->trade_no)->count());
        $this->assertSame(2, (int)$order->fresh()->commission_status);
    }

    public function testCommissionTransferCreatesNoNewCommission()
    {
        $inviter = $this->createUser(['commission_type' => 1]);
        $user = $this->invitee($inviter, ['commission_balance' => 1000, 'balance' => 0]);

        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 600], $this->asUser($user))->assertOk();

        $user = $user->fresh();
        $this->assertSame(400, (int)$user->commission_balance);
        $this->assertSame(600, (int)$user->balance);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(3, (int)$order->status);
        $this->assertSame(0, (int)$order->total_amount);
        $this->assertNull($order->invite_user_id);
        $this->assertSame(0, (int)$order->commission_balance);

        $this->makeOld($order);
        $this->artisan('check:commission');
        $this->assertSame(0, (int)$inviter->fresh()->commission_balance);
        $this->assertSame(0, CommissionLog::where('invite_user_id', $inviter->id)->count());
    }

    public function testCommissionTransferNeedsEnoughCommission()
    {
        $user = $this->createUser(['commission_balance' => 100]);
        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 101], $this->asUser($user))->assertStatus(500);
        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 0], $this->asUser($user))->assertStatus(422);
        $user = $user->fresh();
        $this->assertSame(100, (int)$user->commission_balance);
        $this->assertSame(0, (int)$user->balance);
        $this->assertSame(0, Order::where('user_id', $user->id)->count());
    }
}
