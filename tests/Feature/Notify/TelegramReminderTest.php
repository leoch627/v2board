<?php

namespace Tests\Feature\Notify;

use App\Ext\Notify\NotifyPrefService;
use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\NotifyPref;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\DatabaseTestCase;

class TelegramReminderTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        config(['v2board.telegram_bot_enable' => 1, 'v2board.notify_telegram_remind_enable' => 1]);
    }

    private function optIn($user, bool $expire, bool $traffic): void
    {
        NotifyPrefService::update($user, ['remind_expire_telegram' => $expire, 'remind_traffic_telegram' => $traffic]);
    }

    private function sentTo(int $telegramId): array
    {
        $texts = [];
        Bus::assertDispatched(SendTelegramJob::class, function (SendTelegramJob $job) use ($telegramId, &$texts) {
            $ref = new \ReflectionObject($job);
            $id = $ref->getProperty('telegramId'); $id->setAccessible(true);
            $text = $ref->getProperty('text'); $text->setAccessible(true);
            if ($id->getValue($job) === $telegramId) $texts[] = $text->getValue($job);
            return true;
        });
        return $texts;
    }

    public function testExpireAndTrafficRemindersAreSentToOptedInUsers()
    {
        $expiring = $this->createUser(['telegram_id' => 111, 'expired_at' => time() + 3600 * 5]);
        $this->optIn($expiring, true, false);
        $traffic = $this->createUser(['telegram_id' => 222, 'expired_at' => time() + 86400 * 30, 'transfer_enable' => 100 * 1024 ** 2, 'u' => 50 * 1024 ** 2, 'd' => 46 * 1024 ** 2]);
        $this->optIn($traffic, false, true);

        $this->artisan('notify:remindTelegram')->assertExitCode(0);

        $texts = $this->sentTo(111);
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('到期提醒', $texts[0]);
        $texts = $this->sentTo(222);
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('流量已使用 96%', $texts[0]);
        Bus::assertDispatchedTimes(SendTelegramJob::class, 2);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function testNotSentWithoutOptInBindingOrWhenDisabled()
    {
        // opted out (email prefs on by default) -> nothing on Telegram
        $this->createUser(['telegram_id' => 333, 'expired_at' => time() + 3600]);
        // opted in but not bound
        $unbound = $this->createUser(['expired_at' => time() + 3600]);
        $this->optIn($unbound, true, true);
        // opted in but not due
        $notDue = $this->createUser(['telegram_id' => 444, 'expired_at' => time() + 86400 * 5, 'transfer_enable' => 100, 'u' => 10, 'd' => 0]);
        $this->optIn($notDue, true, true);
        // traffic due but already expired
        $expired = $this->createUser(['telegram_id' => 555, 'expired_at' => time() - 10, 'transfer_enable' => 100, 'u' => 97, 'd' => 0]);
        $this->optIn($expired, false, true);
        Artisan::call('notify:remindTelegram');
        Bus::assertNotDispatched(SendTelegramJob::class);

        $due = $this->createUser(['telegram_id' => 666, 'expired_at' => time() + 3600]);
        $this->optIn($due, true, false);
        config(['v2board.notify_telegram_remind_enable' => 0]);
        Artisan::call('notify:remindTelegram');
        Bus::assertNotDispatched(SendTelegramJob::class);
        config(['v2board.notify_telegram_remind_enable' => 1, 'v2board.telegram_bot_enable' => 0]);
        Artisan::call('notify:remindTelegram');
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    public function testRemindersAreNotRepeatedTheSameDay()
    {
        $user = $this->createUser(['telegram_id' => 777, 'expired_at' => time() + 3600, 'transfer_enable' => 100, 'u' => 96, 'd' => 0]);
        $this->optIn($user, true, true);
        Artisan::call('notify:remindTelegram');
        Artisan::call('notify:remindTelegram');
        Bus::assertDispatchedTimes(SendTelegramJob::class, 2);
    }

    public function testMailReminderStillRespectsEmailFlag()
    {
        $user = $this->createUser(['telegram_id' => 888, 'expired_at' => time() + 3600, 'remind_expire' => 1, 'remind_traffic' => 0]);
        $this->optIn($user, true, false);
        Artisan::call('send:remindMail');
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);

        NotifyPrefService::update($user, ['remind_expire_email' => false]);
        $this->assertSame(0, (int)$user->fresh()->remind_expire);
        $this->assertSame(1, NotifyPref::find($user->id)->remind_expire_telegram);
    }
}
