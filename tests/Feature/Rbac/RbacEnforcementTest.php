<?php

namespace Tests\Feature\Rbac;

use App\Models\AdminRole;
use App\Models\AdminRoleUser;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;

class RbacEnforcementTest extends RbacTestCase
{
    public function testSuperAdminIsUnaffected()
    {
        $super = $this->createAdmin();
        $this->adminGet($super, '/config/fetch')->assertOk();
        $this->adminGet($super, '/payment/fetch')->assertOk();
        $this->adminGet($super, '/ext/settings/fetch')->assertOk();
        $this->adminGet($super, '/ext/rbac/role/fetch')->assertOk();
        $target = $this->createUser();
        $res = $this->adminGet($super, '/user/getUserInfoById', ['id' => $target->id])->assertOk();
        // unchanged core behaviour for super admins (the response is not filtered)
        $this->assertArrayHasKey('password', $res->json('data'));
        $this->adminGet($super, '/ext/rbac/me')->assertOk()->assertJson(['data' => ['is_super' => true, 'role_id' => null]]);
    }

    public function testNonAdminStillGets403()
    {
        $user = $this->createUser();
        $this->adminGet($user, '/user/fetch')->assertStatus(403);
        $this->getJson($this->api('/user/fetch'))->assertStatus(403);
    }

    public function testPresetsExist()
    {
        $support = $this->presetRole('support');
        $this->assertSame('客服', $support->name);
        $this->assertSame(['ticket.*', 'user.read'], $support->permissionList());
        $this->assertTrue($support->is_preset);
        $finance = $this->presetRole('finance');
        $this->assertSame('财务', $finance->name);
        $this->assertSame(['order.read', 'stat.read', 'ext.finance.read'], $finance->permissionList());
    }

    public function testSupportPreset()
    {
        $support = $this->assignRole($this->createAdmin(), $this->presetRole('support'));
        $customer = $this->createUser();
        $ticket = Ticket::create(['user_id' => $customer->id, 'subject' => 'help', 'level' => 0, 'status' => 0, 'reply_status' => 0]);

        $this->adminGet($support, '/ticket/fetch')->assertOk();
        $this->adminPost($support, '/ticket/close', ['id' => $ticket->id])->assertOk();
        $this->adminGet($support, '/user/fetch')->assertOk();
        $this->adminGet($support, '/ext/rbac/me')->assertOk()->assertJson(['data' => [
            'is_super' => false, 'role_name' => '客服', 'permissions' => ['ticket.*', 'user.read'],
        ]]);

        $this->assertDenied($this->adminPost($support, '/user/update', ['id' => $customer->id]), 'user.write');
        $this->assertDenied($this->adminPost($support, '/user/ban', []), 'user.write');
        $this->assertDenied($this->adminGet($support, '/order/fetch'), 'order.read');
        $this->assertDenied($this->adminGet($support, '/config/fetch'), 'config.read');
        $this->assertDenied($this->adminPost($support, '/config/save', ['app_name' => 'x']), 'config.write');
        $this->assertDenied($this->adminGet($support, '/payment/fetch'), 'payment.read');
        $this->assertDenied($this->adminPost($support, '/ext/settings/save', []), 'ext.settings.write');
        $this->assertDenied($this->adminGet($support, '/ext/rbac/role/fetch'), 'ext.rbac.read');
        $this->assertDenied($this->adminPost($support, '/ext/rbac/admin/assign', ['user_id' => $support->id, 'role_id' => 1]), 'ext.rbac.write');
    }

    public function testFinancePreset()
    {
        $finance = $this->assignRole($this->createAdmin(), $this->presetRole('finance'));
        $this->adminGet($finance, '/order/fetch')->assertOk();
        $this->adminGet($finance, '/stat/getOverride')->assertOk();
        $this->assertDenied($this->adminPost($finance, '/order/paid', ['trade_no' => 'x']), 'order.write');
        $this->assertDenied($this->adminGet($finance, '/user/fetch'), 'user.read');
        $this->assertDenied($this->adminGet($finance, '/ticket/fetch'), 'ticket.read');
        $this->assertDenied($this->adminGet($finance, '/payment/fetch'), 'payment.read');
    }

    public function testDenialDoesNotUse403()
    {
        // the compiled admin bundle logs out on any 403; a permission denial must not
        $res = $this->adminGet($this->roleAdmin([]), '/plan/fetch');
        $this->assertNotSame(403, $res->status());
        $this->assertDenied($res, 'plan.read');
        $this->assertStringContainsString('plan.read', $res->json('message'));
    }

    public function testGlobalWildcardExcludesSensitiveResources()
    {
        $all = $this->roleAdmin(['*']);
        $this->adminGet($all, '/plan/fetch')->assertOk();
        $this->adminGet($all, '/ext/audit/log/fetch')->assertOk();
        $this->assertDenied($this->adminGet($all, '/config/fetch'), 'config.read');
        $this->assertDenied($this->adminGet($all, '/payment/fetch'), 'payment.read');
        $this->assertDenied($this->adminGet($all, '/theme/getThemes'), 'theme.read');
        $this->assertDenied($this->adminGet($all, '/system/getSystemStatus'), 'system.read');
        $this->assertDenied($this->adminGet($all, '/ext/settings/fetch'), 'ext.settings.read');
        $this->assertDenied($this->adminGet($all, '/ext/rbac/catalog'), 'ext.rbac.read');
    }

    public function testExplicitGrantOfSensitiveResource()
    {
        $cfg = $this->roleAdmin(['config.read']);
        $this->adminGet($cfg, '/config/fetch')->assertOk();
        $this->assertDenied($this->adminPost($cfg, '/config/save', []), 'config.write');
    }

    public function testRoleThatNoLongerExistsGrantsNothing()
    {
        $admin = $this->createAdmin();
        AdminRoleUser::create(['user_id' => $admin->id, 'role_id' => 999999]);
        $this->assertDenied($this->adminGet($admin, '/plan/fetch'), 'plan.read');
        $this->assertDenied($this->adminGet($admin, '/config/fetch'), 'config.read');
        $this->adminGet($admin, '/ext/rbac/me')->assertOk()->assertJson(['data' => ['is_super' => false, 'permissions' => []]]);
    }

    public function testRoleChangesApplyImmediately()
    {
        $role = $this->makeRole(['plan.read']);
        $admin = $this->assignRole($this->createAdmin(), $role);
        $headers = $this->asUser($admin);
        $this->getJson($this->api('/plan/fetch'), $headers)->assertOk();
        $role->permissions = [];
        $role->save();
        $this->assertDenied($this->getJson($this->api('/plan/fetch'), $headers), 'plan.read');
    }

    public function testRoleAdminNeverSeesPasswordHashes()
    {
        $reader = $this->roleAdmin(['user.read']);
        $inviter = $this->createUser();
        $target = $this->createUser(['invite_user_id' => $inviter->id]);
        $data = $this->adminGet($reader, '/user/getUserInfoById', ['id' => $target->id])->assertOk()->json('data');
        $this->assertSame($target->email, $data['email']);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('password', $data['invite_user']);
        $list = $this->adminGet($reader, '/user/fetch', ['pageSize' => 100])->assertOk()->json('data');
        $this->assertNotEmpty($list);
        foreach ($list as $row) {
            $this->assertArrayNotHasKey('password', $row);
            $this->assertArrayNotHasKey('password_salt', $row);
        }
        $this->assertStringNotContainsString($target->password, $this->adminGet($reader, '/user/fetch')->getContent());
    }

    public function testRoleAdminCannotSeeOrTouchAdminAccounts()
    {
        $editor = $this->roleAdmin(['user.*']);
        $super = $this->createAdmin();
        $normal = $this->createUser();

        $this->assertDenied($this->adminGet($editor, '/user/getUserInfoById', ['id' => $super->id]), 'user.read');
        $this->assertDenied($this->adminPost($editor, '/user/resetSecret', ['id' => $super->id]), 'user.write');
        $this->assertDenied($this->adminPost($editor, '/user/delUser', ['id' => $super->id]), 'user.write');
        $this->assertDenied($this->adminPost($editor, '/user/update', $this->updatePayload($super)), 'user.write');
        $this->assertSame($super->token, $super->fresh()->token);
        $this->assertNotNull(User::find($super->id));

        // user list only shows non-admins
        $ids = array_column($this->adminGet($editor, '/user/fetch', ['pageSize' => 1000])->json('data'), 'id');
        $this->assertContains($normal->id, $ids);
        $this->assertNotContains($super->id, $ids);
        $this->assertNotContains($editor->id, $ids);

        // normal user is editable
        $this->adminPost($editor, '/user/update', $this->updatePayload($normal, ['remarks' => 'vip']))->assertOk();
        $this->assertSame('vip', $normal->fresh()->remarks);
    }

    public function testRoleAdminCannotPromoteUsersThroughUserUpdate()
    {
        $editor = $this->roleAdmin(['user.*']);
        $normal = $this->createUser();
        $this->assertDenied($this->adminPost($editor, '/user/update', $this->updatePayload($normal, ['is_admin' => 1])), 'user.write');
        $this->assertDenied($this->adminPost($editor, '/user/update', $this->updatePayload($normal, ['is_staff' => 1])), 'user.write');
        $this->assertSame(0, (int)$normal->fresh()->is_admin);
        $this->assertSame(0, (int)$normal->fresh()->is_staff);
        // and cannot edit itself (it is an admin)
        $this->assertDenied($this->adminPost($editor, '/user/update', $this->updatePayload($editor)), 'user.write');
    }

    public function testFilterBasedBulkRoutesSkipAdmins()
    {
        $editor = $this->roleAdmin(['user.*']);
        $super = $this->createAdmin(['email' => 'boss@example.com']);
        $normal = $this->createUser(['email' => 'bossy@example.com']);
        // form encoded, like the admin bundle
        $this->post($this->api('/user/ban'), [
            'filter' => [['key' => 'email', 'condition' => '模糊', 'value' => 'boss']],
        ], $this->asUser($editor))->assertOk();
        $this->assertSame(1, (int)$normal->fresh()->banned);
        $this->assertSame(0, (int)$super->fresh()->banned);

        // trying to target admins explicitly matches nothing
        $this->adminPost($editor, '/user/allDel', [
            'filter' => [['key' => 'is_admin', 'condition' => '=', 'value' => '1']],
        ])->assertOk();
        $this->assertNotNull(User::find($super->id));
        $this->assertNotNull(User::find($editor->id));

        // FormRequest-based route, filter sent in the query string of a POST
        \Illuminate\Support\Facades\Queue::fake();
        $this->post($this->api('/user/sendMail') . '?' . http_build_query([
            'filter' => [['key' => 'email', 'condition' => '模糊', 'value' => 'boss']],
        ]), ['subject' => 's', 'content' => 'c'], $this->asUser($editor))->assertOk();
        // boss@ (super admin) and bossy@ match the filter; only the non-admin gets mail
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendEmailJob::class, 1);

        // malformed filter is rejected instead of skipping the scope
        $this->assertDenied($this->adminPost($editor, '/user/ban', ['filter' => 'is_admin']));
    }

    private function updatePayload(User $user, array $override = []): array
    {
        return array_merge([
            'id' => $user->id,
            'email' => $user->email,
            'banned' => (int)$user->banned,
            'is_admin' => (int)$user->is_admin,
            'is_staff' => (int)$user->is_staff,
            'transfer_enable' => (int)$user->transfer_enable,
        ], $override);
    }
}
