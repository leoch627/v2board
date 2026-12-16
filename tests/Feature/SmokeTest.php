<?php

namespace Tests\Feature;

use Tests\DatabaseTestCase;

class SmokeTest extends DatabaseTestCase
{
    public function testUserInfoRequiresAuth()
    {
        $this->getJson('/api/v1/user/info')->assertStatus(403);
    }

    public function testUserCanFetchOwnInfo()
    {
        $user = $this->createUser();
        $this->getJson('/api/v1/user/info', $this->asUser($user))
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);
    }

    public function testAdminCanListUsers()
    {
        $admin = $this->createAdmin();
        $this->getJson('/api/v1/' . $this->adminPath() . '/user/fetch', $this->asUser($admin))
            ->assertOk();
    }

    public function testNonAdminCannotListUsers()
    {
        $user = $this->createUser();
        $this->getJson('/api/v1/' . $this->adminPath() . '/user/fetch', $this->asUser($user))
            ->assertStatus(403);
    }
}
