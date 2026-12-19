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

    public function testPasswordFieldsAreMaskedAndKeptWhenEmpty()
    {
        $admin = $this->createAdmin();
        $base = '/api/v1/' . $this->adminPath() . '/ext/settings';
        $this->postJson($base . '/save', ['oauth_github_client_secret' => 's3cr3t-value'], $this->asUser($admin))->assertOk();
        $this->assertSame('s3cr3t-value', config('v2board.oauth_github_client_secret'));

        $body = $this->getJson($base . '/fetch', $this->asUser($admin))->assertOk()->getContent();
        $this->assertStringNotContainsString('s3cr3t-value', $body);
        $group = collect(json_decode($body, true)['data'])->firstWhere('group', 'oauth');
        $this->assertTrue($group['fields']['oauth_github_client_secret']['has_value']);
        $this->assertSame('', $group['fields']['oauth_github_client_secret']['value']);

        // saving the form with the secret left empty keeps the stored secret
        $this->postJson($base . '/save', ['oauth_github_client_secret' => '', 'oauth_github_enable' => 1], $this->asUser($admin))->assertOk();
        $this->assertSame('s3cr3t-value', config('v2board.oauth_github_client_secret'));
    }
}
