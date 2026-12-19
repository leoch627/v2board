<?php

namespace Tests\Feature\Notify;

use App\Models\NotifyPref;
use Tests\DatabaseTestCase;

class NotifyPrefsTest extends DatabaseTestCase
{
    public function testDefaultsFollowExistingEmailFlags()
    {
        $user = $this->createUser(['remind_expire' => 1, 'remind_traffic' => 0]);
        $data = $this->getJson('/api/v1/user/ext/notify/prefs', $this->asUser($user))->assertOk()->json('data');
        $this->assertSame([
            'remind_expire_email' => 1, 'remind_traffic_email' => 0,
            'remind_expire_telegram' => 0, 'remind_traffic_telegram' => 0,
            'telegram_bound' => false, 'telegram_available' => false,
        ], $data);
    }

    public function testRequiresLogin()
    {
        $this->getJson('/api/v1/user/ext/notify/prefs')->assertStatus(403);
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_expire_email' => 0])->assertStatus(403);
    }

    public function testSaveEmailAndTelegramChannels()
    {
        config(['v2board.telegram_bot_enable' => 1, 'v2board.notify_telegram_remind_enable' => 1]);
        $user = $this->createUser(['telegram_id' => 12345, 'remind_expire' => 1, 'remind_traffic' => 1]);
        $data = $this->postJson('/api/v1/user/ext/notify/prefs', [
            'remind_expire_email' => 0, 'remind_traffic_email' => 1,
            'remind_expire_telegram' => 1, 'remind_traffic_telegram' => '1',
        ], $this->asUser($user))->assertOk()->json('data');
        $this->assertSame(0, $data['remind_expire_email']);
        $this->assertSame(1, $data['remind_expire_telegram']);
        $this->assertSame(1, $data['remind_traffic_telegram']);
        $this->assertTrue($data['telegram_bound']);
        $this->assertTrue($data['telegram_available']);
        $fresh = $user->fresh();
        $this->assertSame(0, (int)$fresh->remind_expire);
        $this->assertSame(1, (int)$fresh->remind_traffic);
        $pref = NotifyPref::find($user->id);
        $this->assertSame(1, $pref->remind_expire_telegram);

        // partial update only touches the given key
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_traffic_telegram' => 0], $this->asUser($user))->assertOk();
        $pref->refresh();
        $this->assertSame(1, $pref->remind_expire_telegram);
        $this->assertSame(0, $pref->remind_traffic_telegram);
        $this->assertSame(0, (int)$user->fresh()->remind_expire);
    }

    public function testTelegramChannelNeedsBindingAndFeature()
    {
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_expire_telegram' => 1], $this->asUser($user))
            ->assertStatus(500)->assertJson(['message' => '本站暂未开启 Telegram 提醒']);
        config(['v2board.telegram_bot_enable' => 1, 'v2board.notify_telegram_remind_enable' => 1]);
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_expire_telegram' => 1], $this->asUser($user))
            ->assertStatus(500)->assertJson(['message' => '请先绑定 Telegram 后再开启 Telegram 提醒']);
        $this->assertNull(NotifyPref::find($user->id));
        // turning it off is always allowed
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_expire_telegram' => 0, 'remind_expire_email' => 0], $this->asUser($user))->assertOk();
        $this->assertSame(0, (int)$user->fresh()->remind_expire);
    }

    public function testValidation()
    {
        $user = $this->createUser();
        $this->postJson('/api/v1/user/ext/notify/prefs', ['remind_expire_email' => 'maybe'], $this->asUser($user))->assertStatus(422);
    }
}
