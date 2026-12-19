<?php

namespace Tests\Feature\Account;

use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class AccountExportTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.rate_limit_enable' => 0]);
    }

    public function testExportContainsOwnDataWithoutSecrets()
    {
        $user = $this->createUser(['balance' => 1234, 'telegram_id' => 42, 'remarks' => 'admin note']);
        $other = $this->createUser();
        $invitee = $this->createUser(['invite_user_id' => $user->id]);
        Order::create(['user_id' => $user->id, 'plan_id' => 1, 'type' => 1, 'period' => 'month_price', 'trade_no' => 'MINE' . uniqid(), 'total_amount' => 990, 'status' => 3, 'callback_no' => 'gateway-secret-ref']);
        Order::create(['user_id' => $other->id, 'plan_id' => 1, 'type' => 1, 'period' => 'month_price', 'trade_no' => 'OTHER' . uniqid(), 'total_amount' => 1, 'status' => 0]);
        $ticket = Ticket::create(['user_id' => $user->id, 'subject' => 'help', 'level' => 0]);
        TicketMessage::create(['user_id' => $user->id, 'ticket_id' => $ticket->id, 'message' => 'hello']);
        TicketMessage::create(['user_id' => $other->id, 'ticket_id' => $ticket->id, 'message' => 'hi from support']);
        DB::table('v2_invite_code')->insert(['user_id' => $user->id, 'code' => 'CODE123', 'status' => 0, 'pv' => 3, 'created_at' => time(), 'updated_at' => time()]);
        DB::table('v2_commission_log')->insert(['invite_user_id' => $user->id, 'user_id' => $invitee->id, 'trade_no' => 'C1', 'order_amount' => 1000, 'get_amount' => 100, 'created_at' => time(), 'updated_at' => time()]);
        $month = strtotime(date('Y-m-01'));
        DB::table('v2_stat_user')->insert([
            ['user_id' => $user->id, 'server_rate' => 1, 'u' => 10, 'd' => 20, 'record_type' => 'd', 'record_at' => $month, 'created_at' => time(), 'updated_at' => time()],
            ['user_id' => $user->id, 'server_rate' => 2, 'u' => 1, 'd' => 2, 'record_type' => 'd', 'record_at' => $month + 86400, 'created_at' => time(), 'updated_at' => time()],
            ['user_id' => $other->id, 'server_rate' => 1, 'u' => 999, 'd' => 999, 'record_type' => 'd', 'record_at' => $month, 'created_at' => time(), 'updated_at' => time()],
        ]);

        $res = $this->get('/api/v1/user/ext/account/export', $this->asUser($user));
        $res->assertOk();
        $this->assertStringContainsString('attachment; filename="account-data-' . $user->id, $res->headers->get('Content-Disposition'));
        $raw = $res->getContent();
        $data = json_decode($raw, true);
        $this->assertIsArray($data);

        $this->assertSame($user->email, $data['profile']['email']);
        $this->assertSame(1234, $data['profile']['balance']);
        $this->assertTrue($data['profile']['telegram_bound']);
        foreach (['password', 'password_algo', 'password_salt', 'token', 'uuid', 'remarks', 'is_admin', 'telegram_id'] as $secret) {
            $this->assertArrayNotHasKey($secret, $data['profile']);
        }
        $this->assertStringNotContainsString($user->token, $raw);
        $this->assertStringNotContainsString($user->uuid, $raw);
        $this->assertStringNotContainsString((string)$user->password, $raw);
        $this->assertStringNotContainsString('admin note', $raw);
        $this->assertStringNotContainsString('auth_data', $raw);

        $this->assertCount(1, $data['orders']);
        $this->assertSame(990, $data['orders'][0]['total_amount']);
        $this->assertArrayNotHasKey('callback_no', $data['orders'][0]);
        $this->assertCount(1, $data['tickets']);
        $this->assertSame(['me', 'support'], array_column($data['tickets'][0]['messages'], 'from'));
        $this->assertSame('CODE123', $data['invite_codes'][0]['code']);
        $this->assertSame(1, $data['invited_users_count']);
        $this->assertSame(100, $data['commission_logs'][0]['get_amount']);
        $this->assertArrayNotHasKey('user_id', $data['commission_logs'][0]);
        $this->assertSame(11, $data['traffic']['total_upload']);
        $this->assertSame(22, $data['traffic']['total_download']);
        $this->assertCount(1, $data['traffic']['by_month']);
    }

    public function testExportIsThrottledAndCanBeDisabled()
    {
        $user = $this->createUser();
        $headers = $this->asUser($user);
        $this->get('/api/v1/user/ext/account/export', $headers)->assertOk();
        $this->getJson('/api/v1/user/ext/account/export', $headers)->assertStatus(429);

        config(['v2board.account_export_enable' => 0]);
        $this->getJson('/api/v1/user/ext/account/export', $this->asUser($this->createUser()))->assertStatus(403);
        $this->getJson('/api/v1/user/ext/account/export')->assertStatus(403);
    }
}
