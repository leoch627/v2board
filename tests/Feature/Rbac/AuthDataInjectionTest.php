<?php

namespace Tests\Feature\Rbac;

use App\Services\AuthService;
use Illuminate\Support\Facades\Cache;

/**
 * Regression for the removed staff API (upstream e695843 / 3cb9902):
 * ?auth_data[is_staff]=1 reached Cache::get() as an array, whose missing keys
 * echo the given values back, so the JWT check was skipped. auth_data must be
 * a non-empty string JWT on every guarded route.
 */
class AuthDataInjectionTest extends RbacTestCase
{
    public function testDecryptRejectsNonStringAuthData()
    {
        $this->assertFalse(AuthService::decryptAuthData(['is_admin' => 1, 'id' => 1]));
        $this->assertFalse(AuthService::decryptAuthData(['is_staff' => '1']));
        $this->assertFalse(AuthService::decryptAuthData(''));
        $this->assertFalse(AuthService::decryptAuthData(null));
        $this->assertFalse(AuthService::decryptAuthData(123));
        $this->assertFalse(AuthService::decryptAuthData('not-a-jwt'));
    }

    public function testArrayAuthDataCannotReachAdminRoutes()
    {
        $victim = $this->createUser();
        $admin = $this->createAdmin();
        $queries = [
            'auth_data[is_admin]=1&id=' . $victim->id,
            'auth_data[is_admin]=1&auth_data[id]=' . $admin->id . '&id=' . $victim->id,
            'auth_data[is_staff]=1&auth_data[is_admin]=1&auth_data[email]=x&id=' . $victim->id,
            'auth_data[]=1&id=' . $victim->id,
        ];
        foreach ($queries as $query) {
            $res = $this->getJson($this->api('/user/getUserInfoById') . '?' . $query);
            $res->assertStatus(403);
            $this->assertStringNotContainsString($victim->password, $res->getContent());
            $this->assertStringNotContainsString($victim->token, $res->getContent());
        }
        // form body injection on a write route
        $this->post($this->api('/user/resetSecret'), ['auth_data' => ['is_admin' => 1], 'id' => $victim->id])->assertStatus(403);
        $this->assertSame($victim->token, $victim->fresh()->token);
    }

    public function testArrayAuthDataIsRejectedEvenWithAPoisonedCache()
    {
        // even if some cache key happens to hold an admin payload, an array never looks it up
        Cache::put('is_admin', ['id' => 1, 'is_admin' => 1], 60);
        $this->getJson($this->api('/config/fetch') . '?auth_data[is_admin]=1')->assertStatus(403);
        $this->getJson($this->api('/config/fetch') . '?auth_data[0]=is_admin')->assertStatus(403);
    }

    public function testArrayAuthDataCannotReachUserRoutes()
    {
        $victim = $this->createUser();
        $this->getJson('/api/v1/user/info?auth_data[id]=' . $victim->id . '&auth_data[email]=' . urlencode($victim->email))
            ->assertStatus(403);
    }

    public function testStaffApiStaysRemoved()
    {
        $victim = $this->createUser();
        $res = $this->getJson('/api/v1/staff/user/getUserInfoById?auth_data[is_staff]=1&id=' . $victim->id);
        $this->assertContains($res->status(), [403, 404]);
        $this->assertStringNotContainsString($victim->password, $res->getContent());
    }

    public function testValidJwtStillWorks()
    {
        $admin = $this->createAdmin();
        $this->getJson($this->api('/config/fetch') . '?auth_data=' . urlencode($this->authData($admin)))->assertOk();
        $this->adminGet($admin, '/config/fetch')->assertOk();
    }
}
