<?php

namespace Tests\Feature\Rbac;

use App\Models\AdminRole;
use App\Models\AdminRoleUser;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

class RbacEscalationTest extends RbacTestCase
{
    public function testSuperAdminManagesRolesAndAdmins()
    {
        $super = $this->createAdmin();
        $res = $this->adminPost($super, '/ext/rbac/role/save', [
            'name' => '运营', 'description' => 'ops', 'permissions' => ['plan.read', 'notice.*', 'plan.read'],
        ])->assertOk();
        $role = AdminRole::find($res->json('data.id'));
        $this->assertSame(['notice.*', 'plan.read'], $role->permissionList());

        $this->adminPost($super, '/ext/rbac/role/save', ['name' => '运营'])->assertStatus(422);
        $this->adminPost($super, '/ext/rbac/role/save', ['name' => 'x', 'permissions' => ['nope.read']])->assertStatus(422);
        $this->adminPost($super, '/ext/rbac/role/save', ['name' => 'y', 'permissions' => ['user.delete']])->assertStatus(422);

        // assign to a normal user: becomes a role admin at once, without logging out
        $staff = $this->createUser();
        $headers = $this->asUser($staff);
        $this->getJson($this->api('/plan/fetch'), $headers)->assertStatus(403);
        $this->adminPost($super, '/ext/rbac/admin/assign', ['email' => $staff->email, 'role_id' => $role->id])->assertOk();
        $this->assertSame(1, (int)$staff->fresh()->is_admin);
        $this->getJson($this->api('/plan/fetch'), $headers)->assertOk();
        $this->assertDenied($this->getJson($this->api('/user/fetch'), $headers), 'user.read');

        $list = collect($this->adminGet($super, '/ext/rbac/admin/fetch')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($list[$super->id]['is_super']);
        $this->assertFalse($list[$staff->id]['is_super']);
        $this->assertSame('运营', $list[$staff->id]['role_name']);
        $this->assertArrayNotHasKey('password', $list[$staff->id]);
        $this->assertArrayNotHasKey('token', $list[$staff->id]);
        $roles = collect($this->adminGet($super, '/ext/rbac/role/fetch')->json('data'))->keyBy('id');
        $this->assertSame(1, $roles[$role->id]['user_count']);

        // assigned role cannot be dropped; preset never
        $this->adminPost($super, '/ext/rbac/role/drop', ['id' => $role->id])->assertStatus(422);
        $this->adminPost($super, '/ext/rbac/role/drop', ['id' => $this->presetRole('support')->id])->assertStatus(422);

        // promote to super admin
        $this->adminPost($super, '/ext/rbac/admin/revoke', ['user_id' => $staff->id, 'mode' => 'super'])->assertOk();
        $this->assertNull(AdminRoleUser::find($staff->id));
        $this->getJson($this->api('/config/fetch'), $headers)->assertOk();

        // demote: no admin rights, sessions ended
        $this->adminPost($super, '/ext/rbac/admin/revoke', ['user_id' => $staff->id, 'mode' => 'demote'])->assertOk();
        $this->assertSame(0, (int)$staff->fresh()->is_admin);
        $this->assertSame([], (array)Cache::get(CacheKey::get('USER_SESSIONS', $staff->id), []));
        $this->getJson($this->api('/plan/fetch'), $headers)->assertStatus(403);

        $this->adminPost($super, '/ext/rbac/role/drop', ['id' => $role->id])->assertOk();
        $this->assertNull(AdminRole::find($role->id));
    }

    public function testSuperAdminCannotChangeOwnRole()
    {
        $super = $this->createAdmin();
        $role = $this->makeRole(['plan.read']);
        $this->assertDenied($this->adminPost($super, '/ext/rbac/admin/assign', ['user_id' => $super->id, 'role_id' => $role->id]));
        $this->assertDenied($this->adminPost($super, '/ext/rbac/admin/revoke', ['user_id' => $super->id, 'mode' => 'demote']));
        $this->assertNull(AdminRoleUser::find($super->id));
        $this->assertSame(1, (int)$super->fresh()->is_admin);
    }

    public function testRoleAdminWithoutRbacGrantCannotManageRoles()
    {
        $admin = $this->roleAdmin(['*', 'user.*']);
        $this->assertDenied($this->adminPost($admin, '/ext/rbac/role/save', ['name' => 'evil', 'permissions' => ['*']]), 'ext.rbac.write');
        $this->assertDenied($this->adminPost($admin, '/ext/rbac/admin/revoke', ['user_id' => $admin->id, 'mode' => 'super']), 'ext.rbac.write');
        $this->assertDenied($this->adminGet($admin, '/ext/rbac/admin/fetch'), 'ext.rbac.read');
    }

    public function testRoleManagerCannotGrantMoreThanItHas()
    {
        $manager = $this->roleAdmin(['ext.rbac.*', 'ticket.*', 'user.read']);
        $ownRoleId = AdminRoleUser::find($manager->id)->role_id;

        // within own permissions: fine
        $id = $this->adminPost($manager, '/ext/rbac/role/save', ['name' => 'junior', 'permissions' => ['ticket.read']])->assertOk()->json('data.id');
        // more than own: refused
        foreach ([['config.write'], ['*'], ['user.write'], ['ticket.*', 'order.read'], ['ext.settings.write']] as $perms) {
            $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/save', ['name' => 'evil' . uniqid(), 'permissions' => $perms]));
        }
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/save', ['id' => $id, 'name' => 'junior', 'permissions' => ['payment.write']]));
        $this->assertSame(['ticket.read'], AdminRole::find($id)->permissionList());

        // own role cannot be edited, even within its own permissions
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/save', ['id' => $ownRoleId, 'name' => 'mine', 'permissions' => ['ticket.*']]));
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/drop', ['id' => $ownRoleId]));

        // roles holding more than the manager cannot be edited or dropped
        $big = $this->makeRole(['config.write']);
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/save', ['id' => $big->id, 'name' => 'tamed', 'permissions' => []]));
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/role/drop', ['id' => $big->id]));
        $this->assertSame(['config.write'], $big->fresh()->permissionList());
    }

    public function testRoleManagerCannotEscalateThroughAssignments()
    {
        $manager = $this->roleAdmin(['ext.rbac.*', 'ticket.*']);
        $small = $this->makeRole(['ticket.read']);
        $big = $this->makeRole(['ticket.*', 'config.write']);
        $super = $this->createAdmin();
        $normal = $this->createUser();

        // to itself
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/assign', ['user_id' => $manager->id, 'role_id' => $small->id]));
        // a role with more permissions
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/assign', ['user_id' => $normal->id, 'role_id' => $big->id]));
        $this->assertSame(0, (int)$normal->fresh()->is_admin);
        // super admins are out of reach
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/assign', ['user_id' => $super->id, 'role_id' => $small->id]));
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/revoke', ['user_id' => $super->id, 'mode' => 'demote']));
        $this->assertNull(AdminRoleUser::find($super->id));
        $this->assertSame(1, (int)$super->fresh()->is_admin);
        // nobody can be made super admin by a role admin, itself included
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/revoke', ['user_id' => $manager->id, 'mode' => 'super']));
        $other = $this->assignRole($this->createAdmin(), $small);
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/revoke', ['user_id' => $other->id, 'mode' => 'super']));
        $this->assertNotNull(AdminRoleUser::find($other->id));
        // an admin whose role holds more cannot be re-assigned or demoted
        $strong = $this->assignRole($this->createAdmin(), $big);
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/assign', ['user_id' => $strong->id, 'role_id' => $small->id]));
        $this->assertDenied($this->adminPost($manager, '/ext/rbac/admin/revoke', ['user_id' => $strong->id, 'mode' => 'demote']));

        // within its own permissions it may create staff and demote them
        $this->adminPost($manager, '/ext/rbac/admin/assign', ['user_id' => $normal->id, 'role_id' => $small->id])->assertOk();
        $this->assertSame(1, (int)$normal->fresh()->is_admin);
        $this->assertSame($small->id, AdminRoleUser::find($normal->id)->role_id);
        $this->adminPost($manager, '/ext/rbac/admin/revoke', ['user_id' => $normal->id, 'mode' => 'demote'])->assertOk();
        $this->assertSame(0, (int)$normal->fresh()->is_admin);
    }

    public function testWildcardRoleAdminCannotTouchRbacOrSettings()
    {
        $all = $this->roleAdmin(['*']);
        $this->assertDenied($this->adminPost($all, '/ext/rbac/role/save', ['name' => 'x', 'permissions' => ['config.*']]), 'ext.rbac.write');
        $this->assertDenied($this->adminPost($all, '/config/save', []), 'config.write');
        $this->assertDenied($this->adminPost($all, '/payment/save', []), 'payment.write');
        $this->assertDenied($this->adminPost($all, '/ext/settings/save', []), 'ext.settings.write');
    }
}
