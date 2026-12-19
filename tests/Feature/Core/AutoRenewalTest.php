<?php

namespace Tests\Feature\Core;

use App\Models\Order;
use App\Models\User;

/** check:renewal, including the upstream "0-yuan renewal" fix (1383631). */
class AutoRenewalTest extends CoreTestCase
{
    private function renewer(array $planAttributes = [], array $userAttributes = []): array
    {
        $plan = $this->createPlan(array_merge(['month_price' => 1000, 'renew' => 1], $planAttributes));
        $user = $this->createUser(array_merge([
            'plan_id' => $plan->id,
            'group_id' => $plan->group_id,
            'transfer_enable' => 100 * self::GB,
            'expired_at' => time() + 86400,
            'auto_renewal' => 1,
            'balance' => 1500,
        ], $userAttributes));
        $this->createOrder($user, ['plan_id' => $plan->id, 'period' => 'month_price', 'status' => 3]);
        return [$plan, $user];
    }

    private function renewalOrders(User $user)
    {
        return Order::where('user_id', $user->id)->where('type', 2)->get();
    }

    public function testRenewsFromBalance()
    {
        [$plan, $user] = $this->renewer();
        $expiredAt = $user->expired_at;

        $this->artisan('check:renewal')->assertExitCode(0);

        $user = $user->fresh();
        $this->assertSame(500, (int)$user->balance);
        $this->assertSame(strtotime('+1 month', $expiredAt), (int)$user->expired_at);
        $this->assertSame(1, (int)$user->auto_renewal);
        $orders = $this->renewalOrders($user);
        $this->assertCount(1, $orders);
        $this->assertSame(3, (int)$orders[0]->status);
        $this->assertSame(1000, (int)$orders[0]->balance_amount);
        $this->assertSame(0, (int)$orders[0]->total_amount);
        $this->assertSame('month_price', $orders[0]->period);
    }

    public function testRemovedPeriodIsNotRenewedForFree()
    {
        // regression for 1383631: a period whose price was removed (NULL) used to pass
        // the balance check (0 < null is false) and renew without charging anything
        [$plan, $user] = $this->renewer([], ['balance' => 0]);
        $plan->month_price = null;
        $plan->quarter_price = 3000;
        $plan->save();
        $expiredAt = $user->expired_at;

        $this->artisan('check:renewal');

        $user = $user->fresh();
        $this->assertSame($expiredAt, (int)$user->expired_at);
        $this->assertSame(0, (int)$user->balance);
        $this->assertSame(0, (int)$user->auto_renewal); // switched off
        $this->assertCount(0, $this->renewalOrders($user));
    }

    public function testInsufficientBalanceTurnsAutoRenewalOff()
    {
        [, $user] = $this->renewer([], ['balance' => 999]);
        $expiredAt = $user->expired_at;
        $this->artisan('check:renewal');
        $user = $user->fresh();
        $this->assertSame($expiredAt, (int)$user->expired_at);
        $this->assertSame(999, (int)$user->balance);
        $this->assertSame(0, (int)$user->auto_renewal);
        $this->assertCount(0, $this->renewalOrders($user));
    }

    public function testNonRenewablePlanTurnsAutoRenewalOff()
    {
        [, $user] = $this->renewer(['renew' => 0]);
        $this->artisan('check:renewal');
        $user = $user->fresh();
        $this->assertSame(1500, (int)$user->balance);
        $this->assertSame(0, (int)$user->auto_renewal);
    }

    public function testOnlyUsersCloseToExpiryWithAutoRenewalAreRenewed()
    {
        [, $far] = $this->renewer([], ['expired_at' => time() + 5 * 86400]);
        [, $off] = $this->renewer([], ['auto_renewal' => 0]);
        [, $expired] = $this->renewer([], ['expired_at' => time() - 60]);

        $this->artisan('check:renewal');

        foreach ([$far, $off, $expired] as $user) {
            $fresh = $user->fresh();
            $this->assertSame((int)$user->expired_at, (int)$fresh->expired_at);
            $this->assertSame(1500, (int)$fresh->balance);
            $this->assertCount(0, $this->renewalOrders($user));
        }
        $this->assertSame(1, (int)$far->fresh()->auto_renewal);
    }

    public function testFailedRenewalLeavesNoLedgerRowAndLaterRenewalIsRecorded()
    {
        [, $broken] = $this->renewer();
        [, $ok] = $this->renewer();
        // the renewal order of the first user throws after the balance was taken inside the transaction
        Order::saving(function (Order $order) use ($broken) {
            if ((int)$order->type === 2 && (int)$order->user_id === $broken->id) {
                throw new \RuntimeException('order insert failed');
            }
        });

        $this->artisan('check:renewal')->assertExitCode(0);

        $this->assertSame(1500, (int)$broken->fresh()->balance);
        $this->assertSame(0, \DB::table('v2_balance_log')->where('user_id', $broken->id)->count(), 'rolled back: no ledger row');
        $row = \DB::table('v2_balance_log')->where('user_id', $ok->id)->where('reason', 'auto_renew')->first();
        $this->assertNotNull($row, 'later renewal is recorded in the ledger');
        $this->assertSame(-1000, (int)$row->delta);
        $this->assertSame(500, (int)$row->balance_after);
    }
}
