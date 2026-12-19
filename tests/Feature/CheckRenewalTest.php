<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * check:renewal 失败路径的回归用例：中途抛错要回滚事务、不把内存里改过的余额写回，
 * 日志里不出现密码哈希和订阅 token。用内存 SQLite 建最小表结构，不需要 MySQL。
 */
class CheckRenewalTest extends TestCase
{
    protected function tearDown(): void
    {
        // Eloquent caches each model's column list (guardable columns) statically. These SQLite tables
        // only have a few columns, so drop the cache or later MySQL tests silently lose attributes on create().
        $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns');
        $property->setAccessible(true);
        $property->setValue(null, []);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');
        Schema::create('v2_user', function (Blueprint $t) {
            $t->increments('id');
            $t->string('email');
            $t->string('password');
            $t->string('token')->nullable();
            $t->integer('plan_id')->nullable();
            $t->integer('expired_at')->nullable();
            $t->integer('balance')->default(0);
            $t->integer('discount')->nullable();
            $t->boolean('auto_renewal')->default(0);
            $t->integer('created_at')->nullable();
            $t->integer('updated_at')->nullable();
        });
        Schema::create('v2_plan', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('month_price')->nullable();
            $t->boolean('renew')->default(1);
            $t->integer('created_at')->nullable();
            $t->integer('updated_at')->nullable();
        });
        Schema::create('v2_order', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('plan_id');
            $t->string('period');
            $t->string('trade_no');
            $t->integer('total_amount')->default(0);
            $t->integer('balance_amount')->nullable();
            $t->integer('discount_amount')->nullable();
            $t->integer('type')->default(1);
            $t->integer('status')->default(0);
            $t->integer('created_at')->nullable();
            $t->integer('updated_at')->nullable();
        });
    }

    private function renewer(int $balance = 1500): User
    {
        $plan = Plan::create(['month_price' => 1000, 'renew' => 1]);
        $user = User::create([
            'email' => 'u' . uniqid() . '@example.com',
            'password' => 'hash-' . uniqid(),
            'token' => 'token-' . uniqid(),
            'plan_id' => $plan->id,
            'expired_at' => time() + 86400,
            'balance' => $balance,
            'auto_renewal' => 1,
        ]);
        Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => 'month_price',
            'trade_no' => uniqid(), 'total_amount' => 1000, 'status' => 3, 'type' => 1,
        ]);
        return $user->fresh();
    }

    public function testExceptionMidTransactionRollsBackAndKeepsLaterRenewals()
    {
        $broken = $this->renewer();
        $ok = $this->renewer();
        // 第一个用户的续费订单保存时抛异常（不是返回 false），此时用户行已在事务里扣过余额
        Order::saving(function (Order $order) use ($broken) {
            if ((int)$order->type === 2 && (int)$order->user_id === $broken->id) {
                throw new \RuntimeException('order insert failed');
            }
        });

        $this->artisan('check:renewal')->assertExitCode(0);

        $this->assertSame(0, DB::transactionLevel(), '续费失败后事务没有回滚');
        $b = $broken->fresh();
        $this->assertSame(1500, (int)$b->balance);
        $this->assertSame($broken->expired_at, (int)$b->expired_at);
        $this->assertSame(0, (int)$b->auto_renewal);
        $this->assertSame(0, Order::where('user_id', $broken->id)->where('type', 2)->count());

        // 后面的用户照常续费，而且确实提交了（不是嵌套在没结束的事务里）
        $o = $ok->fresh();
        $this->assertSame(500, (int)$o->balance);
        $this->assertSame(1, (int)$o->auto_renewal);
        $this->assertSame(1, Order::where('user_id', $ok->id)->where('type', 2)->count());
    }

    public function testFailureLogHasNoCredentials()
    {
        $user = $this->renewer(0); // 余额不足
        Log::spy();

        $this->artisan('check:renewal')->assertExitCode(0);

        $this->assertSame(0, (int)$user->fresh()->auto_renewal);
        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) use ($user) {
            $dump = json_encode($context);
            return $message === '用户自动续费失败,已关闭自动续费'
                && $context === ['user_id' => $user->id, 'error' => 'No enough balance']
                && strpos($dump, $user->password) === false
                && strpos($dump, $user->token) === false;
        })->once();
    }
}
