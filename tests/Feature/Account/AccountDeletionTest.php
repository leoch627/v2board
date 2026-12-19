<?php

namespace Tests\Feature\Account;

use App\Ext\Account\AccountDeletionService;
use App\Models\AccountDeletion;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\DatabaseTestCase;

class AccountDeletionTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.account_self_delete_enable' => 1,
            'v2board.account_delete_grace_days' => 0,
            'v2board.rate_limit_enable' => 0,
        ]);
    }

    private function deleteRequest(User $user, array $data = [], ?array $headers = null)
    {
        return $this->postJson('/api/v1/user/ext/account/delete', array_merge([
            'password' => 'password123',
            'confirm' => 'DELETE',
        ], $data), $headers ?? $this->asUser($user));
    }

    private function seedUserData(User $user): array
    {
        $plan = DB::table('v2_plan')->insertGetId([
            'group_id' => 1, 'transfer_enable' => 100, 'name' => 'Pro', 'show' => 1, 'sort' => 1,
            'renew' => 1, 'created_at' => time(), 'updated_at' => time(),
        ]);
        $user->forceFill([
            'plan_id' => $plan, 'group_id' => 1, 'transfer_enable' => 1024 ** 3, 'expired_at' => time() + 86400,
            'telegram_id' => 998877, 'remarks' => 'vip', 'device_limit' => 3, 'balance' => 500, 'last_login_ip' => ip2long('10.1.2.3'),
        ])->save();
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan, 'type' => 1, 'period' => 'month_price',
            'trade_no' => 'T' . uniqid(), 'total_amount' => 1000, 'status' => 3,
        ]);
        $ticket = Ticket::create(['user_id' => $user->id, 'subject' => 'my secret problem', 'level' => 1]);
        TicketMessage::create(['user_id' => $user->id, 'ticket_id' => $ticket->id, 'message' => 'my phone is 123']);
        TicketMessage::create(['user_id' => 1, 'ticket_id' => $ticket->id, 'message' => 'staff reply quoting 123']);
        DB::table('v2_invite_code')->insert(['user_id' => $user->id, 'code' => 'INV' . uniqid(), 'status' => 0, 'pv' => 0, 'created_at' => time(), 'updated_at' => time()]);
        DB::table('v2_user_oauth')->insert(['user_id' => $user->id, 'provider' => 'github', 'provider_user_id' => (string)$user->id, 'created_at' => time(), 'updated_at' => time()]);
        DB::table('v2_subscribe_log')->insert(['user_id' => $user->id, 'ip' => '203.0.113.5', 'created_at' => time()]);
        return compact('order', 'ticket');
    }

    public function testDisabledByDefault()
    {
        config(['v2board.account_self_delete_enable' => null]);
        $user = $this->createUser();
        $this->deleteRequest($user)->assertStatus(403);
        $this->assertSame(0, AccountDeletion::where('user_id', $user->id)->count());
        $status = $this->getJson('/api/v1/user/ext/account/status', $this->asUser($user))->assertOk()->json('data');
        $this->assertFalse($status['delete_enabled']);
        $this->assertFalse($status['can_delete']);
    }

    public function testRequiresAuthPasswordAndConfirmation()
    {
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/account/delete', ['password' => 'password123', 'confirm' => 'DELETE'])->assertStatus(403);
        $this->deleteRequest($user, ['confirm' => 'yes'])->assertStatus(422);
        $this->deleteRequest($user, ['password' => 'wrong'])->assertStatus(422)->assertJson(['message' => '密码错误']);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function testWrongPasswordIsRateLimited()
    {
        $user = $this->createUser();
        $headers = $this->asUser($user);
        for ($i = 0; $i < 5; $i++) {
            $this->deleteRequest($user, ['password' => 'wrong'], $headers)->assertStatus(422);
        }
        $this->deleteRequest($user, [], $headers)->assertStatus(429);
        $this->assertSame(0, (int)$user->fresh()->banned);
    }

    public function testAdminAndStaffCannotSelfDelete()
    {
        $admin = $this->createAdmin();
        $this->deleteRequest($admin)->assertStatus(403);
        $staff = $this->createUser(['is_staff' => 1]);
        $this->deleteRequest($staff)->assertStatus(403);
    }

    public function testImmediateDeletionAnonymises()
    {
        Event::fake(['ext.account.deleted']);
        $user = $this->createUser();
        $seed = $this->seedUserData($user);
        $oldUuid = $user->uuid;
        $oldToken = $user->token;
        $oldHash = $user->fresh()->password;
        $headers = $this->asUser($user);

        $this->deleteRequest($user, [], $headers)->assertOk()->assertJsonPath('data.status', AccountDeletion::STATUS_DONE);

        $u = User::find($user->id);
        $this->assertSame('deleted-' . $user->id . '@deleted.invalid', $u->email);
        $this->assertNotSame($oldUuid, $u->uuid);
        $this->assertNotSame($oldToken, $u->token);
        $this->assertNotSame($oldHash, $u->password);
        $this->assertFalse(password_verify('password123', $u->password));
        $this->assertNull($u->telegram_id);
        $this->assertNull($u->plan_id);
        $this->assertNull($u->group_id);
        $this->assertNull($u->remarks);
        $this->assertNull($u->last_login_ip);
        $this->assertSame(0, (int)$u->transfer_enable);
        $this->assertSame(1, (int)$u->banned);
        // money and orders kept for accounting
        $this->assertSame(500, (int)$u->balance);
        $this->assertNotNull(Order::find($seed['order']->id));
        // tickets wiped, closed
        $ticket = Ticket::find($seed['ticket']->id);
        $this->assertSame(AccountDeletionService::REMOVED_TEXT, $ticket->subject);
        $this->assertSame(1, (int)$ticket->status);
        $this->assertSame([AccountDeletionService::REMOVED_TEXT], TicketMessage::where('ticket_id', $ticket->id)->pluck('message')->unique()->values()->all());
        $this->assertSame(1, (int)DB::table('v2_invite_code')->where('user_id', $user->id)->value('status'));
        $this->assertSame(0, DB::table('v2_user_oauth')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('v2_subscribe_log')->where('user_id', $user->id)->count());

        // logged out everywhere
        $this->getJson('/api/v1/user/info', $headers)->assertStatus(403);
        $this->assertSame([], (array)Cache::get(CacheKey::get('USER_SESSIONS', $user->id), []));
        // old credentials no longer log in
        $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertStatus(500);

        Event::assertDispatched('ext.account.deleted', function ($name, $payload) use ($user) {
            return $payload[0] === ['user_id' => $user->id];
        });
        $this->assertNull(AccountDeletion::where('user_id', $user->id)->value('request_ip'));
    }

    public function testGracePeriodLogsOutAndLoginCancels()
    {
        config(['v2board.account_delete_grace_days' => 7]);
        Event::fake(['ext.account.deleted']);
        $user = $this->createUser();
        $headers = $this->asUser($user);
        $res = $this->deleteRequest($user, [], $headers)->assertOk()->json('data');
        $this->assertSame(AccountDeletion::STATUS_PENDING, $res['status']);
        $this->assertEqualsWithDelta(time() + 7 * 86400, $res['execute_at'], 5);
        $this->assertSame($user->email, $user->fresh()->email);
        // session ended
        $this->getJson('/api/v1/user/info', $headers)->assertStatus(403);

        // logging in again cancels
        $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertOk();
        $row = AccountDeletion::where('user_id', $user->id)->first();
        $this->assertSame(AccountDeletion::STATUS_CANCELLED, $row->status);
        $this->assertSame('login', $row->cancel_reason);
        $status = $this->getJson('/api/v1/user/ext/account/status', $this->asUser($user))->json('data.deletion');
        $this->assertSame(AccountDeletion::STATUS_CANCELLED, $status['status']);

        // nothing left for the scheduled command
        AccountDeletion::where('id', $row->id)->update(['execute_at' => time() - 10]);
        $this->artisan('account:process-deletions')->assertExitCode(0);
        $this->assertSame($user->email, $user->fresh()->email);
        Event::assertNotDispatched('ext.account.deleted');
    }

    public function testScheduledCommandExecutesDueRequests()
    {
        config(['v2board.account_delete_grace_days' => 3]);
        Event::fake(['ext.account.deleted']);
        $user = $this->createUser();
        $this->deleteRequest($user)->assertOk();
        $other = $this->createUser();

        $this->artisan('account:process-deletions')->assertExitCode(0);
        $this->assertSame($user->email, $user->fresh()->email, 'not due yet');

        AccountDeletion::where('user_id', $user->id)->update(['execute_at' => time() - 1]);
        $this->artisan('account:process-deletions')->assertExitCode(0);
        $this->assertSame('deleted-' . $user->id . '@deleted.invalid', $user->fresh()->email);
        $this->assertSame(AccountDeletion::STATUS_DONE, AccountDeletion::where('user_id', $user->id)->value('status'));
        $this->assertSame($other->email, $other->fresh()->email);
        Event::assertDispatchedTimes('ext.account.deleted', 1);
    }

    public function testCommandCancelsWhenUserLoggedInWithoutEvent()
    {
        config(['v2board.account_delete_grace_days' => 1]);
        $user = $this->createUser();
        $this->deleteRequest($user)->assertOk();
        AccountDeletion::where('user_id', $user->id)->update(['execute_at' => time() - 1, 'requested_at' => time() - 100]);
        // a session created after the request, without the login event having run
        Cache::put(CacheKey::get('USER_SESSIONS', $user->id), ['abc' => ['ip' => '1.1.1.1', 'login_at' => time()]]);
        $this->artisan('account:process-deletions')->assertExitCode(0);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertSame(AccountDeletion::STATUS_CANCELLED, AccountDeletion::where('user_id', $user->id)->value('status'));
    }

    public function testRepeatRequestKeepsOnePendingRow()
    {
        config(['v2board.account_delete_grace_days' => 5]);
        $user = $this->createUser();
        $this->deleteRequest($user)->assertOk();
        $svc = new AccountDeletionService();
        $svc->request($user->fresh());
        $this->assertSame(1, AccountDeletion::where('user_id', $user->id)->count());
    }

    public function testTwoFactorHookRequiresCode()
    {
        if (!class_exists(\App\Ext\TwoFactor\TwoFactorService::class)) {
            eval('namespace App\Ext\TwoFactor; class TwoFactorService { public static $enabled = []; '
                . 'public function isEnabled($user) { return in_array($user->id, self::$enabled); } '
                . 'public function verify($user, $code) { return $code === "123456"; } }');
        }
        $ref = new \ReflectionClass(\App\Ext\TwoFactor\TwoFactorService::class);
        if (!$ref->hasProperty('enabled')) {
            $this->markTestSkipped('real two-factor service present; covered by its own tests');
        }
        $user = $this->createUser();
        \App\Ext\TwoFactor\TwoFactorService::$enabled = [$user->id];
        $headers = $this->asUser($user);
        $this->assertTrue($this->getJson('/api/v1/user/ext/account/status', $headers)->json('data.two_factor_required'));
        $this->deleteRequest($user, [], $headers)->assertStatus(422)->assertJson(['need_code' => true]);
        $this->deleteRequest($user, ['code' => '000000'], $headers)->assertStatus(422)->assertJson(['message' => '两步验证码错误']);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->deleteRequest($user, ['code' => '123456'], $headers)->assertOk();
        $this->assertSame(1, (int)$user->fresh()->banned);
        \App\Ext\TwoFactor\TwoFactorService::$enabled = [];
    }

    public function testAdminCanListCancelAndExecute()
    {
        config(['v2board.account_delete_grace_days' => 7]);
        $admin = $this->createAdmin();
        $a = $this->createUser();
        $b = $this->createUser();
        $this->deleteRequest($a)->assertOk();
        $this->deleteRequest($b)->assertOk();
        $headers = $this->asUser($admin);
        $base = '/api/v1/' . $this->adminPath() . '/ext/account/deletion';

        $list = $this->getJson($base . '/fetch?status=0', $headers)->assertOk()->json();
        $this->assertSame(2, $list['total']);
        $this->assertArrayNotHasKey('request_ip', $list['data'][0]);

        $this->postJson($base . '/cancel', ['user_id' => $a->id], $headers)->assertOk();
        $this->assertSame(AccountDeletion::STATUS_CANCELLED, AccountDeletion::where('user_id', $a->id)->value('status'));
        $this->postJson($base . '/cancel', ['user_id' => $a->id], $headers)->assertStatus(404);

        $this->postJson($base . '/execute', ['user_id' => $b->id], $headers)->assertOk();
        $this->assertSame(1, (int)$b->fresh()->banned);

        // users cannot reach admin endpoints
        $this->getJson($base . '/fetch', $this->asUser($this->createUser()))->assertStatus(403);
    }
}
