<?php

namespace Tests\Feature\Rbac;

use App\Services\Rbac\PermissionCatalog;
use App\Services\Rbac\RbacService;
use Illuminate\Support\Facades\Route;

class PermissionCatalogTest extends RbacTestCase
{
    private function permissionsOf(array $catalog, string $resource): array
    {
        foreach ($catalog['resources'] as $item) {
            if ($item['resource'] === $resource) {
                $out = [];
                foreach ($item['permissions'] as $p) $out[$p['key']] = $p['routes'];
                return $out + ['__sensitive' => $item['sensitive']];
            }
        }
        $this->fail("resource {$resource} not in catalog");
    }

    public function testCatalogIsDerivedFromAdminRoutes()
    {
        $catalog = PermissionCatalog::build();
        $user = $this->permissionsOf($catalog, 'user');
        $this->assertContains('GET user/fetch', $user['user.read']);
        $this->assertContains('GET user/getUserInfoById', $user['user.read']);
        $this->assertContains('POST user/dumpCSV', $user['user.read'], 'override: export is read');
        $this->assertContains('POST user/update', $user['user.write']);
        $this->assertContains('POST user/ban', $user['user.write']);
        $this->assertFalse($user['__sensitive']);

        $order = $this->permissionsOf($catalog, 'order');
        $this->assertContains('POST order/detail', $order['order.read'], 'override: detail is read');
        $this->assertContains('POST order/paid', $order['order.write']);

        $server = $this->permissionsOf($catalog, 'server');
        $this->assertContains('POST server/trojan/save', $server['server.write']);
        $this->assertContains('GET server/manage/getNodes', $server['server.read']);

        foreach (['config', 'payment', 'theme', 'system', 'ext.settings', 'ext.rbac'] as $sensitive) {
            $this->assertTrue($this->permissionsOf($catalog, $sensitive)['__sensitive'], $sensitive);
        }
        $this->assertContains('GET ext/audit/log/fetch', $this->permissionsOf($catalog, 'ext.audit')['ext.audit.read']);
        $this->assertContains('POST ext/oauth/delete', $this->permissionsOf($catalog, 'ext.oauth')['ext.oauth.write']);
        $this->assertContains('POST ext/bulk/preview', $this->permissionsOf($catalog, 'ext.bulk')['ext.bulk.read'], 'route action override');
        $this->assertContains('POST ext/bulk/execute', $this->permissionsOf($catalog, 'ext.bulk')['ext.bulk.write']);
        $this->assertContains('GET ext/rbac/me', $catalog['any']);
        $this->assertSame([], $catalog['uncatalogued']);
        // Horizon dashboard runs the admin middleware too: queue monitor => system (sensitive)
        $system = $this->permissionsOf($catalog, 'system');
        $this->assertContains('GET monitor/api/stats', $system['system.read']);
        $this->assertContains('POST monitor/api/jobs/retry/{id}', $system['system.write']);
    }

    public function testCatalogNeverExposesTheSecurePath()
    {
        $json = json_encode(PermissionCatalog::build());
        $this->assertStringNotContainsString($this->adminPath(), $json);
        $admin = $this->createAdmin();
        $res = $this->adminGet($admin, '/ext/rbac/catalog');
        $res->assertOk();
        $this->assertStringNotContainsString($this->adminPath(), $res->getContent());
    }

    public function testRoutesAddedLaterAreCataloguedAndDeniedByDefault()
    {
        Route::group(['prefix' => 'api/v1/' . $this->adminPath(), 'middleware' => ['api', 'admin']], function () {
            Route::get('/ext/newfeature/fetch', function () {
                return response(['data' => 'secret-report']);
            });
            Route::post('/ext/newfeature/run', function () {
                return response(['data' => 'ran']);
            });
        });
        $catalog = PermissionCatalog::build();
        $perms = $this->permissionsOf($catalog, 'ext.newfeature');
        $this->assertSame(['GET ext/newfeature/fetch'], $perms['ext.newfeature.read']);
        $this->assertSame(['POST ext/newfeature/run'], $perms['ext.newfeature.write']);

        $support = $this->assignRole($this->createAdmin(), $this->presetRole('support'));
        $this->assertDenied($this->adminGet($support, '/ext/newfeature/fetch'), 'ext.newfeature.read');

        $granted = $this->roleAdmin(['ext.newfeature.read']);
        $this->adminGet($granted, '/ext/newfeature/fetch')->assertOk()->assertJson(['data' => 'secret-report']);
        $this->assertDenied($this->adminPost($granted, '/ext/newfeature/run'), 'ext.newfeature.write');

        $super = $this->createAdmin();
        $this->adminPost($super, '/ext/newfeature/run')->assertOk();
    }

    public function testUncataloguedAdminRoutesAreDeniedToRoleAdmins()
    {
        // admin middleware outside the secure path: cannot be mapped to a permission
        Route::group(['prefix' => 'api/v1/rogue', 'middleware' => ['api', 'admin']], function () {
            Route::get('/thing', function () {
                return response(['data' => 'x']);
            });
        });
        $this->assertContains('GET api/v1/rogue/thing', PermissionCatalog::build()['uncatalogued']);
        $everything = $this->roleAdmin(['*']);
        $this->assertDenied($this->withHeaders($this->asUser($everything))->getJson('/api/v1/rogue/thing'), 'uncatalogued');
        $super = $this->createAdmin();
        $this->withHeaders($this->asUser($super))->getJson('/api/v1/rogue/thing')->assertOk();
    }

    public function testMalformedRouteOverrideIsUncatalogued()
    {
        Route::group(['prefix' => 'api/v1/' . $this->adminPath(), 'middleware' => ['api', 'admin']], function () {
            Route::get('/ext/weird/fetch', ['uses' => function () {
                return response(['data' => 'x']);
            }, 'rbac' => 'Not A Permission']);
        });
        $this->assertDenied($this->adminGet($this->roleAdmin(['*']), '/ext/weird/fetch'), 'uncatalogued');
    }

    public function testGrantMatching()
    {
        $this->assertTrue(RbacService::grants(['user.read'], 'user.read'));
        $this->assertFalse(RbacService::grants(['user.read'], 'user.write'));
        $this->assertTrue(RbacService::grants(['ticket.*'], 'ticket.write'));
        $this->assertFalse(RbacService::grants(['ticket.*'], 'user.read'));
        $this->assertTrue(RbacService::grants(['*'], 'plan.write'));
        $this->assertTrue(RbacService::grants(['*'], 'ext.audit.read'));
        foreach (['config.read', 'payment.write', 'theme.write', 'system.read', 'ext.settings.write', 'ext.rbac.write'] as $sensitive) {
            $this->assertFalse(RbacService::grants(['*'], $sensitive), $sensitive);
        }
        $this->assertTrue(RbacService::grants(['config.*'], 'config.write'));
        $this->assertTrue(RbacService::grants(['ext.rbac.read'], 'ext.rbac.read'));
        // prefix of a resource is not a wildcard
        $this->assertFalse(RbacService::grants(['ext.*'], 'ext.audit.read'));
    }

    public function testCoversPreventsGrantingMore()
    {
        $this->assertTrue(RbacService::covers(['ticket.*', 'user.read'], ['ticket.read', 'user.read']));
        $this->assertTrue(RbacService::covers(['ticket.*'], ['ticket.*']));
        $this->assertFalse(RbacService::covers(['ticket.read', 'ticket.write'], ['ticket.*']), 'resource wildcard also covers future routes');
        $this->assertFalse(RbacService::covers(['ticket.*'], ['user.read']));
        $this->assertFalse(RbacService::covers(['user.read'], ['*']));
        $this->assertTrue(RbacService::covers(['*'], ['plan.*', 'user.write']));
        $this->assertFalse(RbacService::covers(['*'], ['config.read']));
        $this->assertFalse(RbacService::covers(['*'], ['ext.rbac.*']));
    }

    public function testNormalizeValidatesPermissions()
    {
        [$list, $errors] = RbacService::normalize(['user.read', 'ticket.*', 'user.read', '*']);
        $this->assertSame([], $errors);
        $this->assertSame(['*', 'ticket.*', 'user.read'], $list);

        [, $errors] = RbacService::normalize(['nope.read']);
        $this->assertNotEmpty($errors, 'unknown resource');
        [, $errors] = RbacService::normalize(['user.delete', 'USER.READ', 'user', ['x']]);
        $this->assertCount(4, $errors);
        [, $errors] = RbacService::normalize('user.read');
        $this->assertNotEmpty($errors);
        // unknown permission already stored on the role (e.g. preset for a feature not installed) is kept
        [$list, $errors] = RbacService::normalize(['missing.read'], ['missing.read']);
        $this->assertSame([], $errors);
        $this->assertSame(['missing.read'], $list);
    }
}
