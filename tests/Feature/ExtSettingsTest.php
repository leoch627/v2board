<?php

namespace Tests\Feature;

use App\Utils\ExtSchema;
use Tests\DatabaseTestCase;

class ExtSettingsTest extends DatabaseTestCase
{
    public function testAdminCanFetchExtSettings()
    {
        $admin = $this->createAdmin();
        $this->getJson('/api/v1/' . $this->adminPath() . '/ext/settings/fetch', $this->asUser($admin))
            ->assertOk()
            ->assertJsonStructure(['data']);
    }

    public function testNonAdminCannotFetchExtSettings()
    {
        $user = $this->createUser();
        $this->getJson('/api/v1/' . $this->adminPath() . '/ext/settings/fetch', $this->asUser($user))
            ->assertStatus(403);
    }

    public function testSaveIgnoresUnregisteredKeys()
    {
        $admin = $this->createAdmin();
        $this->postJson('/api/v1/' . $this->adminPath() . '/ext/settings/save', ['app_name' => 'hacked'], $this->asUser($admin))
            ->assertOk();
        $this->assertNotSame('hacked', config('v2board.app_name'));
    }

    public function testSchemaStatementSplitter()
    {
        $sql = "-- comment; with semicolon\nCREATE TABLE IF NOT EXISTS a (x int);\nALTER TABLE a ADD y int COMMENT 'p;q';\n";
        $this->assertSame([
            'CREATE TABLE IF NOT EXISTS a (x int)',
            "ALTER TABLE a ADD y int COMMENT 'p;q'",
        ], ExtSchema::statements($sql));
    }
}
