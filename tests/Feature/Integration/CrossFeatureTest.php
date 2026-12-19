<?php

namespace Tests\Feature\Integration;

use App\Ext\TwoFactor\Totp;
use App\Ext\TwoFactor\TwoFactorService;
use App\Ext\Webhook\UrlGuard;
use App\Models\UserTwoFactor;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Rbac\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Rbac\RbacTestCase;

/**
 * Wiring between features that were built in separate workstreams.
 */
class CrossFeatureTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.rate_limit_enable' => 0]);
        UrlGuard::$resolver = function () {
            return ['93.184.216.34'];
        };
    }

    protected function tearDown(): void
    {
        UrlGuard::$resolver = null;
        parent::tearDown();
    }

    private function enrol($user): string
    {
        $setup = TwoFactorService::beginSetup($user);
        TwoFactorService::confirmSetup($user, Totp::code($setup['secret'], Totp::step()));
        return $setup['secret'];
    }

    private function nextCode($user, string $secret): string
    {
        $record = UserTwoFactor::where('user_id', $user->id)->first();
        return Totp::code($secret, max(Totp::step(), (int)$record->last_used_step + 1));
    }

    private function webhook(): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'name' => 'it', 'url' => 'https://hooks.example.com/x', 'secret' => 'integration-secret-0123',
            'events' => ['*'], 'enabled' => 1,
        ]);
    }

    public function testAccountDeletionRequiresTwoFactorCodeAndCleansUp()
    {
        config(['v2board.account_self_delete_enable' => 1, 'v2board.account_delete_grace_days' => 0]);
        $user = $this->createUser();
        $secret = $this->enrol($user);
        DB::table('v2_notify_pref')->insert(['user_id' => $user->id, 'remind_expire_telegram' => 1, 'remind_traffic_telegram' => 0, 'created_at' => time(), 'updated_at' => time()]);
        $headers = $this->asUser($user);
        $send = function (array $extra) use ($headers) {
            return $this->postJson('/api/v1/user/ext/account/delete', array_merge(['password' => 'password123', 'confirm' => 'DELETE'], $extra), $headers);
        };

        $this->assertTrue($this->getJson('/api/v1/user/ext/account/status', $headers)->json('data.two_factor_required'));
        $send([])->assertStatus(422)->assertJson(['need_code' => true]);
        $send(['code' => '000000'])->assertStatus(422);
        $this->assertSame(0, (int)$user->fresh()->banned);

        $send(['code' => $this->nextCode($user, $secret)])->assertOk();
        $fresh = $user->fresh();
        $this->assertSame(1, (int)$fresh->banned);
        $this->assertStringEndsWith('@deleted.invalid', $fresh->email);
        $this->assertFalse(UserTwoFactor::where('user_id', $user->id)->exists(), '2FA secret removed with the account');
        $this->assertFalse(DB::table('v2_notify_pref')->where('user_id', $user->id)->exists(), 'notify prefs removed');
    }

    public function testBulkBalanceAdjustmentIsRecordedInLedger()
    {
        $super = $this->createAdmin();
        $user = $this->createUser(['remarks' => 'it-bal', 'balance' => 1000]);
        $filter = [['key' => 'remarks', 'condition' => '=', 'value' => 'it-bal']];
        $count = $this->adminPost($super, '/ext/bulk/preview', ['filter' => $filter])->assertOk()->json('data.count');
        $this->adminPost($super, '/ext/bulk/execute', [
            'filter' => $filter, 'action' => 'balance', 'params' => ['mode' => 'adjust', 'amount' => 250], 'expected_count' => $count,
        ])->assertOk();

        $row = DB::table('v2_balance_log')->where('user_id', $user->id)->first();
        $this->assertNotNull($row, 'ledger row written');
        $this->assertSame(250, (int)$row->delta);
        $this->assertSame(1250, (int)$row->balance_after);
        $this->assertSame('bulk_adjust', $row->reason);
        $this->assertSame($super->id, (int)$row->operator_id);
    }

    public function testLeakDetectionAndNodeEventsReachWebhooks()
    {
        Queue::fake();
        $this->webhook();
        $user = $this->createUser();

        // leak detection (audit) now fires an ext.* event instead of a missing service
        config(['v2board.sub_leak_detect_enable' => 1, 'v2board.sub_leak_ip_threshold' => 2, 'v2board.sub_leak_window_minutes' => 60, 'v2board.sub_leak_action' => 'notify']);
        \App\Services\Audit\SubscribeLogService::detectLeak($user, '203.0.113.1');
        \App\Services\Audit\SubscribeLogService::detectLeak($user, '198.51.100.1');
        \App\Services\Audit\SubscribeLogService::detectLeak($user, '192.0.2.1');
        $leak = WebhookDelivery::where('event', 'ext.subscribe.leak_detected')->first();
        $this->assertNotNull($leak, 'leak delivered to webhook');
        $this->assertStringNotContainsString('203.0.113.1', json_encode($leak->payload), 'no IP list in the webhook payload');

        Event::dispatch('ext.node.offline', [['server_id' => 1, 'type' => 'vless', 'name' => 'n1', 'last_check_at' => time()]]);
        $this->assertTrue(WebhookDelivery::where('event', 'ext.node.offline')->exists());
    }

    public function testRoleAdminsCanManageTheirOwnTwoFactorButNotSensitiveAreas()
    {
        $admin = $this->roleAdmin(['*']);
        $this->adminGet($admin, '/ext/2fa/self/status')->assertOk();
        $this->assertDenied($this->adminGet($admin, '/ext/webhook/fetch'), 'ext.webhook.read');
        $this->assertDenied($this->adminGet($admin, '/ext/backup/status'), 'ext.backup.read');
        $this->assertDenied($this->adminPost($admin, '/ext/2fa/reset', ['user_id' => 1]), 'ext.2fa.write');
    }

    public function testEveryAdminRouteIsCatalogued()
    {
        $this->assertSame([], PermissionCatalog::build()['uncatalogued']);
    }

    public function testFinancePresetReachesFinanceReadRoutesOnly()
    {
        $admin = $this->assignRole($this->createAdmin(), $this->presetRole('finance'));
        $this->adminGet($admin, '/ext/finance/ledger/fetch')->assertOk();
        $this->assertDenied($this->adminPost($admin, '/ext/finance/refund/create', ['order_id' => 1, 'amount' => 1, 'method' => 'balance']));
    }
}
