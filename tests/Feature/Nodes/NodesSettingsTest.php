<?php

namespace Tests\Feature\Nodes;

use App\Ext\Settings\NodesSettings;
use App\Utils\ExtSettings;
use Illuminate\Validation\ValidationException;
use Tests\DatabaseTestCase;

class NodesSettingsTest extends DatabaseTestCase
{
    public function testSettingsGroupAndDefaults()
    {
        $groups = collect(ExtSettings::fetch())->keyBy('group');
        $this->assertArrayHasKey('nodes', $groups->all());
        $fields = $groups['nodes']['fields'];
        $this->assertSame(0, $fields['node_alert_enable']['value']);
        $this->assertSame(0, $fields['node_load_alert_enable']['value']);
        $this->assertSame(600, NodesSettings::int('node_alert_offline_seconds'));
        $this->assertTrue(NodesSettings::on('node_user_stat_enable'));
    }

    public function testChatIdValidation()
    {
        ExtSettings::save(['node_alert_telegram_chat_id' => '-1001234567890']);
        $this->assertSame('-1001234567890', NodesSettings::value('node_alert_telegram_chat_id'));
        ExtSettings::save(['node_alert_telegram_chat_id' => '@my_channel']);
        $this->expectException(ValidationException::class);
        ExtSettings::save(['node_alert_telegram_chat_id' => 'https://t.me/x']);
    }

    public function testOfflineThresholdMinimum()
    {
        $this->expectException(ValidationException::class);
        ExtSettings::save(['node_alert_offline_seconds' => 5]);
    }

    public function testModulesAreLoaded()
    {
        $html = $this->get('/' . $this->adminPath())->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/admin/70-nodes.js', $html);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/user/70-node-traffic.js', $html);
        $this->assertStringContainsString('"user_traffic":true', $html);
    }

    public function testScheduleHasNodeCommands()
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(function ($e) {
            return $e->command;
        })->implode("\n");
        $this->assertStringContainsString('nodes:check', $events);
        $this->assertStringContainsString('nodes:cleanup', $events);
    }
}
