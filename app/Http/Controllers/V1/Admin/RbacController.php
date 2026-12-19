<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminRole;
use App\Models\AdminRoleUser;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Rbac\PermissionCatalog;
use App\Services\Rbac\RbacGuard;
use App\Services\Rbac\RbacService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin roles & permissions (area: rbac).
 *
 * All routes here belong to the sensitive resource "ext.rbac": role admins
 * reach them only when ext.rbac.read / ext.rbac.write is granted by name, and
 * even then can only manage roles and admins whose permissions are a subset
 * of their own, never themselves and never super admins.
 */
class RbacController extends Controller
{
    /** Own role and permissions (open to every admin). */
    public function me(Request $request)
    {
        $ctx = RbacGuard::current($request);
        return response(['data' => [
            'id' => (int)$request->input('user.id'),
            'is_super' => $ctx['super'],
            'role_id' => $ctx['role_id'],
            'role_name' => $ctx['role_name'],
            'permissions' => $ctx['permissions'],
        ]]);
    }

    public function catalog()
    {
        return response(['data' => PermissionCatalog::build()]);
    }

    public function roleFetch()
    {
        $counts = AdminRoleUser::select('role_id', DB::raw('count(*) as c'))->groupBy('role_id')->pluck('c', 'role_id');
        $roles = AdminRole::orderBy('id')->get()->map(function (AdminRole $role) use ($counts) {
            return [
                'id' => $role->id,
                'slug' => $role->slug,
                'name' => $role->name,
                'description' => $role->description,
                'permissions' => $role->permissionList(),
                'is_preset' => (bool)$role->is_preset,
                'user_count' => (int)($counts[$role->id] ?? 0),
                'created_at' => $role->created_at,
                'updated_at' => $role->updated_at,
            ];
        });
        return response(['data' => $roles]);
    }

    public function roleSave(Request $request)
    {
        $request->validate([
            'id' => 'nullable|integer|min:1',
            'name' => 'required|string|max:64',
            'description' => 'nullable|string|max:255',
            'permissions' => 'nullable|array|max:500',
        ], [
            'name.required' => '角色名称不能为空',
        ]);
        $ctx = RbacGuard::current($request);
        $role = null;
        if ($request->input('id')) {
            $role = AdminRole::find((int)$request->input('id'));
            if (!$role) abort(404, '角色不存在');
            if (!$ctx['super']) {
                if ((int)$ctx['role_id'] === (int)$role->id) abort(RbacGuard::DENY_STATUS, '无权限：不能修改自己的角色');
                if (!RbacService::covers($ctx['permissions'], $role->permissionList())) {
                    abort(RbacGuard::DENY_STATUS, '无权限：该角色拥有你没有的权限');
                }
            }
        }
        [$permissions, $errors] = RbacService::normalize($request->input('permissions', []), $role ? $role->permissionList() : []);
        if ($errors) abort(422, implode('；', array_slice($errors, 0, 5)));
        if (!$ctx['super'] && !RbacService::covers($ctx['permissions'], $permissions)) {
            abort(RbacGuard::DENY_STATUS, '无权限：不能授予你自己没有的权限');
        }
        $name = trim((string)$request->input('name'));
        if (AdminRole::where('name', $name)->when($role, function ($q) use ($role) {
            $q->where('id', '!=', $role->id);
        })->exists()) {
            abort(422, '角色名称已存在');
        }
        $role = $role ?: new AdminRole();
        $role->name = $name;
        $role->description = $request->input('description');
        $role->permissions = $permissions;
        $role->save();
        return response(['data' => ['id' => $role->id]]);
    }

    public function roleDrop(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $role = AdminRole::find((int)$request->input('id'));
        if (!$role) abort(404, '角色不存在');
        $ctx = RbacGuard::current($request);
        if (!$ctx['super'] && ((int)$ctx['role_id'] === (int)$role->id || !RbacService::covers($ctx['permissions'], $role->permissionList()))) {
            abort(RbacGuard::DENY_STATUS, '无权限：不能删除该角色');
        }
        if ($role->is_preset) abort(422, '内置预设角色不能删除，可修改其权限');
        if (AdminRoleUser::where('role_id', $role->id)->exists()) {
            abort(422, '仍有管理员使用该角色，请先改派或撤销');
        }
        $role->delete();
        return response(['data' => true]);
    }

    /** Admin users (is_admin=1) and their role. Never returns password hashes or tokens. */
    public function adminFetch()
    {
        $admins = User::where('is_admin', 1)->orderBy('id')
            ->get(['id', 'email', 'banned', 'last_login_at', 'created_at']);
        $assignments = AdminRoleUser::whereIn('user_id', $admins->pluck('id'))->get()->keyBy('user_id');
        $roles = AdminRole::whereIn('id', $assignments->pluck('role_id'))->get()->keyBy('id');
        $data = $admins->map(function (User $u) use ($assignments, $roles) {
            $a = $assignments[$u->id] ?? null;
            $role = $a ? ($roles[$a->role_id] ?? null) : null;
            return [
                'id' => $u->id,
                'email' => $u->email,
                'banned' => (int)$u->banned,
                'last_login_at' => $u->last_login_at,
                'is_super' => $a === null,
                'role_id' => $a ? $a->role_id : null,
                'role_name' => $role ? $role->name : ($a ? '(角色已删除)' : null),
            ];
        });
        return response(['data' => $data]);
    }

    /** Assigns a role to a user; a non-admin user becomes a role admin (is_admin=1). */
    public function adminAssign(Request $request)
    {
        $request->validate([
            'user_id' => 'required_without:email|nullable|integer|min:1',
            'email' => 'required_without:user_id|nullable|email',
            'role_id' => 'required|integer|min:1',
        ]);
        $target = $request->input('user_id')
            ? User::find((int)$request->input('user_id'))
            : User::where('email', $request->input('email'))->first();
        if (!$target) abort(404, '用户不存在');
        $role = AdminRole::find((int)$request->input('role_id'));
        if (!$role) abort(404, '角色不存在');
        $ctx = RbacGuard::current($request);
        $actorId = (int)$request->input('user.id');
        if ((int)$target->id === $actorId) abort(RbacGuard::DENY_STATUS, '不能修改自己的角色');
        $current = AdminRoleUser::find($target->id);
        if (!$ctx['super']) {
            if ($target->is_admin && !$current) abort(RbacGuard::DENY_STATUS, '无权限：不能修改超级管理员');
            if ($current) {
                $currentRole = AdminRole::find($current->role_id);
                if (!RbacService::covers($ctx['permissions'], $currentRole ? $currentRole->permissionList() : [])) {
                    abort(RbacGuard::DENY_STATUS, '无权限：该管理员拥有你没有的权限');
                }
            }
            if (!RbacService::covers($ctx['permissions'], $role->permissionList())) {
                abort(RbacGuard::DENY_STATUS, '无权限：不能授予你自己没有的权限');
            }
        }
        DB::transaction(function () use ($target, $role, $actorId) {
            $assignment = AdminRoleUser::find($target->id) ?: new AdminRoleUser(['user_id' => $target->id]);
            $assignment->role_id = $role->id;
            $assignment->assigned_by = $actorId;
            $assignment->save();
            if (!$target->is_admin) {
                User::where('id', $target->id)->update(['is_admin' => 1]);
            }
        });
        RbacService::refreshAuthCache((int)$target->id);
        return response(['data' => true]);
    }

    /**
     * mode=demote: removes admin rights (is_admin=0) and the role, and ends the user's sessions.
     * mode=super:  removes the role, making the admin a super admin (super admins only).
     */
    public function adminRevoke(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|min:1',
            'mode' => 'required|in:demote,super',
        ]);
        $target = User::find((int)$request->input('user_id'));
        if (!$target || !$target->is_admin) abort(404, '管理员不存在');
        $ctx = RbacGuard::current($request);
        if ((int)$target->id === (int)$request->input('user.id')) abort(RbacGuard::DENY_STATUS, '不能修改自己的权限');
        $current = AdminRoleUser::find($target->id);
        $mode = $request->input('mode');
        if (!$ctx['super']) {
            if ($mode === 'super') abort(RbacGuard::DENY_STATUS, '无权限：只有超级管理员可以设置超级管理员');
            if (!$current) abort(RbacGuard::DENY_STATUS, '无权限：不能修改超级管理员');
            $currentRole = AdminRole::find($current->role_id);
            if (!RbacService::covers($ctx['permissions'], $currentRole ? $currentRole->permissionList() : [])) {
                abort(RbacGuard::DENY_STATUS, '无权限：该管理员拥有你没有的权限');
            }
        }
        if ($mode === 'super') {
            if (!$current) abort(422, '该用户已是超级管理员');
            $current->delete();
            return response(['data' => true]);
        }
        DB::transaction(function () use ($target) {
            AdminRoleUser::where('user_id', $target->id)->delete();
            User::where('id', $target->id)->update(['is_admin' => 0]);
        });
        (new AuthService($target))->removeAllSession();
        return response(['data' => true]);
    }
}
