<?php

namespace Tests\Feature\Account;

use Tests\DatabaseTestCase;

class AccountUiTest extends DatabaseTestCase
{
    public function testModulesAreLoaded()
    {
        $user = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/user/80-account.js', $user);
        $this->assertStringContainsString('/assets/ext/user/81-ticket-attachment.js', $user);
        $admin = $this->get('/' . $this->adminPath())->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/admin/80-account.js', $admin);
        $this->assertStringContainsString('/assets/ext/admin/81-ticket-attachment.js', $admin);
        // both copies of the shared ticket attachment module must stay identical
        $this->assertFileEquals(public_path('assets/ext/user/81-ticket-attachment.js'), public_path('assets/ext/admin/81-ticket-attachment.js'));
    }

    public function testSettingsGroupsAndSafeDefaults()
    {
        $groups = collect($this->getJson('/api/v1/' . $this->adminPath() . '/ext/settings/fetch', $this->asUser($this->createAdmin()))
            ->assertOk()->json('data'))->keyBy('group');
        $this->assertTrue($groups->has('account'));
        $this->assertTrue($groups->has('ticket_attachment'));
        $account = $groups['account']['fields'];
        $this->assertSame(0, (int)$account['account_self_delete_enable']['value']);
        $this->assertSame(7, (int)$account['account_delete_grace_days']['value']);
        $this->assertSame(0, (int)$groups['ticket_attachment']['fields']['ticket_attachment_enable']['value']);
    }
}
