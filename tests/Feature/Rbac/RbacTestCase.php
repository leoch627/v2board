<?php

namespace Tests\Feature\Rbac;

use App\Models\AdminRole;
use App\Models\AdminRoleUser;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\DatabaseTestCase;

abstract class RbacTestCase extends DatabaseTestCase
{
    protected function api(string $path): string
    {
        return '/api/v1/' . $this->adminPath() . $path;
    }

    protected function makeRole(array $permissions, string $name = null): AdminRole
    {
        return AdminRole::create([
            'name' => $name ?? ('role-' . uniqid()),
            'permissions' => $permissions,
        ]);
    }

    protected function assignRole(User $user, AdminRole $role): User
    {
        AdminRoleUser::create(['user_id' => $user->id, 'role_id' => $role->id]);
        return $user;
    }

    /** An is_admin=1 user limited to the given permissions. */
    protected function roleAdmin(array $permissions, array $attributes = []): User
    {
        return $this->assignRole($this->createAdmin($attributes), $this->makeRole($permissions));
    }

    protected function presetRole(string $slug): AdminRole
    {
        return AdminRole::where('slug', $slug)->firstOrFail();
    }

    protected function adminGet(User $user, string $path, array $query = []): TestResponse
    {
        return $this->withHeaders($this->asUser($user))->getJson($this->api($path) . ($query ? '?' . http_build_query($query) : ''));
    }

    protected function adminPost(User $user, string $path, array $data = []): TestResponse
    {
        return $this->withHeaders($this->asUser($user))->postJson($this->api($path), $data);
    }

    protected function assertDenied(TestResponse $response, ?string $permission = null): void
    {
        $response->assertStatus(401);
        if ($permission !== null) {
            $response->assertJson(['permission' => $permission]);
            $this->assertSame($permission, $response->headers->get('X-Rbac-Denied'));
        }
    }
}
