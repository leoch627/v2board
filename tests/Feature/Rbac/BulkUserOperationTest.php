<?php

namespace Tests\Feature\Rbac;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\BulkUserJob;
use App\Models\Plan;
use App\Models\User;
use App\Services\Bulk\BulkUserService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

class BulkUserOperationTest extends RbacTestCase
{
    const GB = 1073741824;

    private $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = $this->createAdmin(['email' => 'super-' . uniqid() . '@admin.test']);
    }

    /** Users tagged by remarks so filters only match this test's rows. */
    private function tagged(string $tag, int $n, array $attributes = []): array
    {
        $users = [];
        for ($i = 0; $i < $n; $i++) {
            $users[] = $this->createUser(array_merge(['remarks' => $tag], $attributes));
        }
        return $users;
    }

    private function filterFor(string $tag): array
    {
        return [['key' => 'remarks', 'condition' => '=', 'value' => $tag]];
    }

    private function preview(array $filter, string $action = null, array $params = [], User $as = null): array
    {
        $data = ['filter' => $filter];
        if ($action) $data += ['action' => $action, 'params' => $params];
        return $this->adminPost($as ?: $this->super, '/ext/bulk/preview', $data)->assertOk()->json('data');
    }

    private function execute(array $filter, string $action, array $params, int $expected = null, User $as = null)
    {
        $expected = $expected ?? $this->preview($filter, null, [], $as)['count'];
        return $this->adminPost($as ?: $this->super, '/ext/bulk/execute', [
            'filter' => $filter, 'action' => $action, 'params' => $params, 'expected_count' => $expected,
        ]);
    }

    public function testPreviewCountsAndSamples()
    {
        $users = $this->tagged('pv', 12);
        $this->tagged('other', 2);
        $data = $this->preview($this->filterFor('pv'));
        $this->assertSame(12, $data['count']);
        $this->assertCount(10, $data['sample']);
        $this->assertSame(['id', 'email'], array_keys($data['sample'][0]));
        $this->assertSame($users[0]->id, $data['sample'][0]['id']);

        // core filter format: fuzzy match, GB conversion, plan "null"
        $this->createUser(['email' => 'needle-' . uniqid() . '@x.test', 'remarks' => 'pv2', 'transfer_enable' => 50 * self::GB]);
        $this->createUser(['remarks' => 'pv2', 'transfer_enable' => 5 * self::GB]);
        $this->assertSame(1, $this->preview([['key' => 'email', 'condition' => '模糊', 'value' => 'needle-'], ['key' => 'remarks', 'condition' => '=', 'value' => 'pv2']])['count']);
        $this->assertSame(1, $this->preview([['key' => 'transfer_enable', 'condition' => '>', 'value' => '10'], ['key' => 'remarks', 'condition' => '=', 'value' => 'pv2']])['count']);
        $this->assertSame(2, $this->preview([['key' => 'plan_id', 'condition' => '=', 'value' => 'null'], ['key' => 'remarks', 'condition' => '=', 'value' => 'pv2']])['count']);
    }

    public function testInvalidFiltersAndParamsAreRejected()
    {
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [['key' => 'password', 'condition' => '=', 'value' => 'x']]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [['key' => 'id', 'condition' => 'or 1=1', 'value' => '1']]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [['key' => 'id', 'condition' => '=', 'value' => ['x']]]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [], 'action' => 'drop_table'])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [], 'action' => 'extend_expiry', 'params' => ['days' => 0]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [], 'action' => 'balance', 'params' => ['mode' => 'set', 'amount' => -5]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/preview', ['filter' => [], 'action' => 'change_plan', 'params' => ['plan_id' => 999999]])->assertStatus(422);
        $this->adminPost($this->super, '/ext/bulk/execute', ['filter' => [], 'action' => 'add_traffic', 'params' => ['gb' => 1]])->assertStatus(422);
    }

    public function testExecuteRequiresTheCurrentPreviewCount()
    {
        $this->tagged('cnt', 3);
        $res = $this->execute($this->filterFor('cnt'), 'add_traffic', ['gb' => 1], 2);
        $res->assertStatus(422);
        $this->assertStringContainsString('请重新预览', $res->json('message'));
        $this->assertSame(0, BulkUserJob::count());
        $this->execute($this->filterFor('nobody'), 'add_traffic', ['gb' => 1], 0)->assertStatus(422);
    }

    public function testExtendExpiry()
    {
        $future = time() + 10 * 86400;
        $past = time() - 5 * 86400;
        $a = $this->createUser(['remarks' => 'exp', 'expired_at' => $future]);
        $b = $this->createUser(['remarks' => 'exp', 'expired_at' => $past]);
        $c = $this->createUser(['remarks' => 'exp', 'expired_at' => null]);
        $job = $this->execute($this->filterFor('exp'), 'extend_expiry', ['days' => 30])->assertOk()->json('data');

        $this->assertSame($future + 30 * 86400, (int)$a->fresh()->expired_at);
        $this->assertEqualsWithDelta(time() + 30 * 86400, (int)$b->fresh()->expired_at, 5, 'expired: counted from now');
        $this->assertNull($c->fresh()->expired_at, 'permanent users untouched');
        $this->assertEquals(['matched' => 3, 'succeeded' => 2, 'skipped' => 1, 'failed' => 0, 'status' => 'done'],
            array_intersect_key($job, array_flip(['matched', 'succeeded', 'skipped', 'failed', 'status'])));
        $this->assertSame(['长期有效' => 1], $job['summary']['skipped_reasons']);

        $this->execute($this->filterFor('exp'), 'extend_expiry', ['days' => 7, 'from_now_if_expired' => 0])->assertOk();
        $this->assertEqualsWithDelta(time() + 37 * 86400, (int)$b->fresh()->expired_at, 5);
    }

    public function testAddTrafficInChunks()
    {
        $n = BulkUserService::CHUNK + 5;
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            // raw insert: password_hash() per user would make this test slow
            $rows[] = [
                'email' => 'trf' . $i . '-' . uniqid() . '@x.test', 'password' => 'x', 'uuid' => \App\Utils\Helper::guid(true),
                'token' => \App\Utils\Helper::guid(), 'remarks' => 'trf', 'transfer_enable' => 10 * self::GB,
                'created_at' => time(), 'updated_at' => time(),
            ];
        }
        User::insert($rows);
        $job = $this->execute($this->filterFor('trf'), 'add_traffic', ['gb' => 5])->assertOk()->json('data');
        $this->assertSame($n, $job['matched']);
        $this->assertSame($n, $job['succeeded']);
        $this->assertSame($n, User::where('remarks', 'trf')->where('transfer_enable', 15 * self::GB)->count());

        $this->execute($this->filterFor('trf'), 'add_traffic', ['gb' => -100])->assertOk();
        $this->assertSame($n, User::where('remarks', 'trf')->where('transfer_enable', 0)->count(), 'never below zero');
    }

    public function testChangePlanSetsGroup()
    {
        $plan = Plan::create([
            'group_id' => 7, 'transfer_enable' => 100, 'name' => 'Pro', 'speed_limit' => 300, 'device_limit' => 3,
            'show' => 1, 'renew' => 1, 'content' => '', 'sort' => 1,
        ]);
        [$u1, $u2] = $this->tagged('pln', 2, ['transfer_enable' => self::GB]);
        $this->execute($this->filterFor('pln'), 'change_plan', ['plan_id' => $plan->id])->assertOk();
        $u1 = $u1->fresh();
        $this->assertSame($plan->id, (int)$u1->plan_id);
        $this->assertSame(7, (int)$u1->group_id);
        $this->assertSame(self::GB, (int)$u1->transfer_enable);

        $this->execute($this->filterFor('pln'), 'change_plan', ['plan_id' => $plan->id, 'apply_plan_traffic' => 1, 'apply_plan_limits' => 1])->assertOk();
        $u2 = $u2->fresh();
        $this->assertSame(100 * self::GB, (int)$u2->transfer_enable);
        $this->assertSame(3, (int)$u2->device_limit);
        $this->assertSame(300, (int)$u2->speed_limit);
    }

    public function testBalanceChangesFireEventsPerUser()
    {
        Event::fake(['ext.balance.changed']);
        $rich = $this->createUser(['remarks' => 'bal', 'balance' => 1000]);
        $poor = $this->createUser(['remarks' => 'bal', 'balance' => 100]);
        $job = $this->execute($this->filterFor('bal'), 'balance', ['mode' => 'adjust', 'amount' => -500])->assertOk()->json('data');

        $this->assertSame(500, (int)$rich->fresh()->balance);
        $this->assertSame(100, (int)$poor->fresh()->balance, 'would go negative: skipped');
        $this->assertSame(1, $job['succeeded']);
        $this->assertSame(['余额不足' => 1], $job['summary']['skipped_reasons']);
        Event::assertDispatchedTimes('ext.balance.changed', 1);
        Event::assertDispatched('ext.balance.changed', function ($name, $payload) use ($rich, $job) {
            $p = $payload[0];
            return $p['user_id'] === $rich->id && $p['delta'] === -500 && $p['balance_after'] === 500
                && $p['reason'] === 'bulk_adjust' && $p['ref_type'] === 'bulk_job' && $p['ref_id'] === $job['id']
                && $p['operator_id'] === $this->super->id;
        });

        $job = $this->execute($this->filterFor('bal'), 'balance', ['mode' => 'set', 'amount' => 100])->assertOk()->json('data');
        $this->assertSame(100, (int)$rich->fresh()->balance);
        $this->assertSame(1, $job['succeeded']);
        $this->assertSame(['余额未变化' => 1], $job['summary']['skipped_reasons']);
        Event::assertDispatchedTimes('ext.balance.changed', 2);
        Event::assertDispatched('ext.balance.changed', function ($name, $payload) use ($rich) {
            return $payload[0]['user_id'] === $rich->id && $payload[0]['delta'] === -400 && $payload[0]['balance_after'] === 100;
        });
    }

    public function testSendMailQueuesTheExistingMailJob()
    {
        Queue::fake();
        $users = $this->tagged('mail', 3);
        $job = $this->execute($this->filterFor('mail'), 'send_mail', ['subject' => 'Hello', 'content' => 'News'])->assertOk()->json('data');
        $this->assertSame(3, $job['succeeded']);
        Queue::assertPushed(SendEmailJob::class, 3);
        Queue::assertPushedOn('send_email_mass', SendEmailJob::class);
    }

    public function testSendTelegramOnlyToBoundUsers()
    {
        Queue::fake();
        $this->tagged('tg', 2);
        $this->createUser(['remarks' => 'tg', 'telegram_id' => 123456789]);
        $this->adminPost($this->super, '/ext/bulk/execute', [
            'filter' => $this->filterFor('tg'), 'action' => 'send_telegram', 'params' => ['message' => 'hi'], 'expected_count' => 3,
        ])->assertStatus(422); // bot disabled
        config(['v2board.telegram_bot_enable' => 1]);
        $job = $this->execute($this->filterFor('tg'), 'send_telegram', ['message' => 'hi'])->assertOk()->json('data');
        $this->assertSame(1, $job['succeeded']);
        $this->assertSame(2, $job['skipped']);
        $this->assertSame(['未绑定 Telegram' => 2], $job['summary']['skipped_reasons']);
        Queue::assertPushed(SendTelegramJob::class, 1);
        Queue::assertPushedOn('send_telegram', SendTelegramJob::class);
    }

    public function testJobsAreRecordedAndListed()
    {
        $this->tagged('rec', 2);
        $id = $this->execute($this->filterFor('rec'), 'add_traffic', ['gb' => 1])->assertOk()->json('data.id');
        $job = BulkUserJob::find($id);
        $this->assertSame($this->super->id, $job->admin_id);
        $this->assertSame($this->super->email, $job->admin_email);
        $this->assertSame($this->filterFor('rec'), $job->filter);
        $this->assertSame(['gb' => 1], $job->params);
        $this->assertNotNull($job->finished_at);

        $res = $this->adminGet($this->super, '/ext/bulk/job/fetch')->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->assertSame($id, $res->json('data.0.id'));
        $this->adminGet($this->super, '/ext/bulk/job/detail', ['id' => $id])->assertOk()->assertJson(['data' => ['id' => $id, 'action_label' => '增加流量']]);
        $this->adminGet($this->super, '/ext/bulk/job/detail', ['id' => 999999])->assertStatus(404);
    }

    public function testRoleAdminBulkOperationsNeverTouchAdmins()
    {
        Event::fake(['ext.balance.changed']);
        $operator = $this->roleAdmin(['ext.bulk.*']);
        $normal = $this->createUser(['remarks' => 'mix', 'balance' => 0]);
        $otherAdmin = $this->createAdmin(['remarks' => 'mix', 'balance' => 0]);
        $preview = $this->preview($this->filterFor('mix'), null, [], $operator);
        $this->assertSame(1, $preview['count']);
        $this->execute($this->filterFor('mix'), 'balance', ['mode' => 'set', 'amount' => 999], 1, $operator)->assertOk();
        $this->assertSame(999, (int)$normal->fresh()->balance);
        $this->assertSame(0, (int)$otherAdmin->fresh()->balance);
        Event::assertDispatched('ext.balance.changed', function ($n, $p) use ($operator) {
            return $p[0]['operator_id'] === $operator->id;
        });

        $reader = $this->roleAdmin(['ext.bulk.read']);
        $this->preview($this->filterFor('mix'), null, [], $reader);
        $this->assertDenied($this->adminPost($reader, '/ext/bulk/execute', ['filter' => $this->filterFor('mix'), 'action' => 'add_traffic', 'params' => ['gb' => 1], 'expected_count' => 1]), 'ext.bulk.write');
        $this->assertDenied($this->adminPost($this->roleAdmin(['user.*']), '/ext/bulk/preview', ['filter' => []]), 'ext.bulk.read');
    }
}
