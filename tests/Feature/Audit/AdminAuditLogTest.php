<?php

namespace Tests\Feature\Audit;

use App\Models\AdminAuditLog;
use App\Services\Audit\AdminAuditLogger;
use App\Services\Audit\ParamMasker;
use Illuminate\Http\Request;
use Tests\DatabaseTestCase;

class AdminAuditLogTest extends DatabaseTestCase
{
    private function api(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }

    public function testMaskerMasksSensitiveKeysRecursively()
    {
        $masked = ParamMasker::mask([
            'email' => 'a@example.com',
            'password' => 'hunter2',
            'empty_password' => '',
            'auth_data' => 'jwt',
            'config' => [
                'pid' => '1001',
                'key' => 'merchant-key',
                'stripe_sk_live' => 'sk_live_x',
                'nested' => [['client_secret' => 's', 'name' => 'ok', 'webhook_key' => 'w']],
            ],
            'telegram_bot_token' => '123:abc',
            'server_token' => 'node-secret',
            'email_password' => 'smtp',
            'app_key' => 'base64:xx',
            'password_limit_count' => 5,
            'recaptcha_site_key' => 'public',
            'SECRET_Value' => 'x',
            'items' => ['plain', 'values'],
            'smtp_pass' => 'p',
            'notify_webhook_url' => 'https://hooks.example.com/T000/secret-path',
            'sentry_dsn' => 'https://k@sentry.example.com/1',
            'passport_route' => 'not-a-secret',
        ]);
        $this->assertSame('******', $masked['smtp_pass']);
        $this->assertSame('******', $masked['notify_webhook_url']);
        $this->assertSame('******', $masked['sentry_dsn']);
        $this->assertSame('not-a-secret', $masked['passport_route']);
        $this->assertSame('a@example.com', $masked['email']);
        $this->assertSame('******', $masked['password']);
        $this->assertSame('', $masked['empty_password']);
        $this->assertSame('******', $masked['auth_data']);
        $this->assertSame('1001', $masked['config']['pid']);
        $this->assertSame('******', $masked['config']['key']);
        $this->assertSame('******', $masked['config']['stripe_sk_live']);
        $this->assertSame('******', $masked['config']['nested'][0]['client_secret']);
        $this->assertSame('******', $masked['config']['nested'][0]['webhook_key']);
        $this->assertSame('ok', $masked['config']['nested'][0]['name']);
        $this->assertSame('******', $masked['telegram_bot_token']);
        $this->assertSame('******', $masked['server_token']);
        $this->assertSame('******', $masked['email_password']);
        $this->assertSame('******', $masked['app_key']);
        $this->assertSame('******', $masked['SECRET_Value']);
        $this->assertSame(5, $masked['password_limit_count']);
        $this->assertSame('public', $masked['recaptcha_site_key']);
        $this->assertSame(['plain', 'values'], $masked['items']);
    }

    public function testMaskerTruncatesLargeValuesAndScrubsSecurePath()
    {
        $masked = ParamMasker::mask([
            'long' => str_repeat('a', 2000),
            'list' => range(1, 120),
            'url' => 'https://x.test/abcdefgh123/user',
            'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => 1]]]]]]],
        ], ['abcdefgh123']);
        $this->assertLessThan(600, mb_strlen($masked['long']));
        $this->assertStringContainsString('truncated 2000 chars', $masked['long']);
        $this->assertCount(ParamMasker::MAX_ITEMS + 1, $masked['list']);
        $this->assertSame('70 more items', $masked['list']['__truncated__']);
        $this->assertSame('https://x.test/{admin}/user', $masked['url']);
        $this->assertStringContainsString('[depth limit]', json_encode($masked['deep']));
    }

    public function testPostRequestIsAuditedWithMaskedParamsAndWithoutSecurePath()
    {
        $admin = $this->createAdmin();
        $this->postJson($this->api('/ext/settings/save'), [
            'password' => 'P@ssw0rd!',
            'nested' => ['deep' => ['api_key' => 'k-123', 'note' => 'hello']],
            'list' => [['secret' => 's1'], ['secret' => 's2']],
            'echo' => 'path ' . $this->adminPath(),
        ], $this->asUser($admin) + ['User-Agent' => 'AuditTest/1.0'])->assertOk();

        $log = AdminAuditLog::where('admin_id', $admin->id)->orderBy('id', 'DESC')->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->email, $log->admin_email);
        $this->assertSame('POST', $log->method);
        $this->assertSame('api/v1/{admin}/ext/settings/save', $log->path);
        $this->assertSame('ExtSettingController@save', $log->action);
        $this->assertSame(200, $log->status_code);
        $this->assertSame('AuditTest/1.0', $log->user_agent);
        $params = json_decode($log->params, true);
        $this->assertSame('******', $params['password']);
        $this->assertSame('******', $params['nested']['deep']['api_key']);
        $this->assertSame('hello', $params['nested']['deep']['note']);
        $this->assertSame('******', $params['list'][0]['secret']);
        $this->assertArrayNotHasKey('user', $params);

        $raw = json_encode($log->getAttributes());
        $this->assertStringNotContainsString($this->adminPath(), $raw);
        $this->assertStringNotContainsString('P@ssw0rd!', $raw);
        $this->assertStringNotContainsString('k-123', $raw);
    }

    public function testGetRequestsAreNotAudited()
    {
        $admin = $this->createAdmin();
        $before = AdminAuditLog::count();
        $this->getJson($this->api('/user/fetch'), $this->asUser($admin))->assertOk();
        $this->getJson($this->api('/ext/settings/fetch'), $this->asUser($admin))->assertOk();
        $this->assertSame($before, AdminAuditLog::count());
    }

    public function testUnauthenticatedOrNonAdminRequestsAreNotAudited()
    {
        $user = $this->createUser();
        $before = AdminAuditLog::count();
        $this->postJson($this->api('/user/resetSecret'), ['id' => $user->id], $this->asUser($user))->assertStatus(403);
        $this->postJson($this->api('/user/resetSecret'), ['id' => $user->id])->assertStatus(403);
        $this->assertSame($before, AdminAuditLog::count());
    }

    public function testTargetAndErrorStatusAreRecorded()
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $this->postJson($this->api('/user/resetSecret'), ['id' => $user->id], $this->asUser($admin))->assertOk();
        $log = AdminAuditLog::orderBy('id', 'DESC')->first();
        $this->assertSame('UserController@resetSecret', $log->action);
        $this->assertSame('user', $log->target_type);
        $this->assertSame((string)$user->id, $log->target_id);

        $this->postJson($this->api('/user/resetSecret'), ['id' => 99999999], $this->asUser($admin))->assertStatus(500);
        $log = AdminAuditLog::orderBy('id', 'DESC')->first();
        $this->assertSame(500, $log->status_code);
        $this->assertSame('99999999', $log->target_id);

        $this->postJson($this->api('/order/paid'), ['trade_no' => 'T-404'], $this->asUser($admin));
        $log = AdminAuditLog::orderBy('id', 'DESC')->first();
        $this->assertSame('order', $log->target_type);
        $this->assertSame('T-404', $log->target_id);
        $this->assertGreaterThanOrEqual(400, $log->status_code);
    }

    public function testArrayTargetIdIsIgnored()
    {
        $this->assertSame([null, null], AdminAuditLogger::target('api/v1/{admin}/user/update', ['id' => ['x' => 1]]));
        $this->assertSame(['server.vmess', '7'], AdminAuditLogger::target('api/v1/{admin}/server/vmess/update', ['id' => 7]));
    }

    public function testLoggerFailureDoesNotBreakRequest()
    {
        $this->app->instance(AdminAuditLogger::class, new class extends AdminAuditLogger {
            public function record(Request $request, $response, array $input): void
            {
                throw new \RuntimeException('database down');
            }
        });
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $this->postJson($this->api('/user/resetSecret'), ['id' => $user->id], $this->asUser($admin))
            ->assertOk()
            ->assertJsonPath('data', true);
    }

    public function testAdminCanListFilterAndViewDetail()
    {
        $admin = $this->createAdmin(['email' => 'boss' . uniqid() . '@example.com']);
        $other = $this->createAdmin();
        $user = $this->createUser();
        $this->postJson($this->api('/user/resetSecret'), ['id' => $user->id], $this->asUser($admin))->assertOk();
        $this->postJson($this->api('/ext/settings/save'), ['token' => 'tok'], $this->asUser($other))->assertOk();

        $res = $this->getJson($this->api('/ext/audit/log/fetch?admin=' . urlencode(substr($admin->email, 0, 8))), $this->asUser($admin))
            ->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->assertSame('UserController@resetSecret', $res->json('data.0.action'));
        $this->assertArrayNotHasKey('params', $res->json('data.0'));

        $res = $this->getJson($this->api('/ext/audit/log/fetch?admin=' . $other->id . '&keyword=settings'), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('total'));

        $res = $this->getJson($this->api('/ext/audit/log/fetch?target_id=' . $user->id), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('total'));

        $res = $this->getJson($this->api('/ext/audit/log/fetch?date_from=2000-01-01&date_to=2000-01-02'), $this->asUser($admin))->assertOk();
        $this->assertSame(0, $res->json('total'));
        $res = $this->getJson($this->api('/ext/audit/log/fetch?date_from=' . date('Y-m-d') . '&date_to=' . date('Y-m-d') . '&admin=' . $other->id), $this->asUser($admin))->assertOk();
        $this->assertSame(1, $res->json('total'));

        $id = AdminAuditLog::where('admin_id', $other->id)->value('id');
        $this->getJson($this->api('/ext/audit/log/detail?id=' . $id), $this->asUser($admin))
            ->assertOk()
            ->assertJsonPath('data.params.token', '******')
            ->assertJsonPath('data.admin_id', $other->id);
        $this->getJson($this->api('/ext/audit/log/detail?id=999999999'), $this->asUser($admin))->assertStatus(404);
    }

    public function testFilterInputTypesAreValidated()
    {
        $admin = $this->createAdmin();
        $this->getJson($this->api('/ext/audit/log/fetch?admin[]=1'), $this->asUser($admin))->assertStatus(422);
        $this->getJson($this->api('/ext/audit/log/fetch?keyword[x]=1'), $this->asUser($admin))->assertStatus(422);
        $this->getJson($this->api('/ext/audit/log/fetch?page_size=100000'), $this->asUser($admin))->assertStatus(422);
        $this->getJson($this->api('/ext/audit/log/fetch?method=GET'), $this->asUser($admin))->assertStatus(422);
        $this->getJson($this->api('/ext/audit/log/detail?id[]=1'), $this->asUser($admin))->assertStatus(422);
    }

    public function testCsvExport()
    {
        $admin = $this->createAdmin();
        AdminAuditLog::insert([
            'admin_id' => $admin->id,
            'admin_email' => $admin->email,
            'method' => 'POST',
            'path' => 'api/v1/{admin}/user/update',
            'action' => '=HYPERLINK("http://evil")',
            'params' => '{"password":"******"}',
            'status_code' => 200,
            'created_at' => time(),
        ]);
        $res = $this->get($this->api('/ext/audit/log/export?admin=' . $admin->id), $this->asUser($admin));
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $csv = $res->getContent();
        $this->assertStringContainsString('管理员邮箱', $csv);
        $this->assertStringContainsString($admin->email, $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString($this->adminPath(), $csv);
    }

    public function testNonAdminCannotUseAuditEndpoints()
    {
        $user = $this->createUser();
        foreach (['/ext/audit/log/fetch', '/ext/audit/log/detail?id=1', '/ext/audit/log/export'] as $path) {
            $this->getJson($this->api($path), $this->asUser($user))->assertStatus(403);
            $this->getJson($this->api($path))->assertStatus(403);
        }
    }

    public function testSanitizePath()
    {
        $this->assertSame('api/v1/{admin}/user/update', AdminAuditLogger::sanitizePath('api/v1/SeCrEt1234/user/update', 'secret1234'));
        $this->assertSame('api/v1/staff/user/update', AdminAuditLogger::sanitizePath('api/v1/staff/user/update', 'secret1234'));
    }
}
