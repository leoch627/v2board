<?php

namespace Tests\Feature\Notify;

use App\Models\CheckinLog;
use App\Models\NotifyPref;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class TelegramCommandsTest extends TelegramTestCase
{
    public function testUnboundUserIsAskedToBind()
    {
        foreach (['/expire', '/sub', '/remind', '/checkin'] as $command) {
            config(['v2board.notify_checkin_enable' => 1, 'v2board.notify_telegram_remind_enable' => 1]);
            $this->sendCommand($command, 555)->assertOk();
            $this->assertStringContainsString('请先绑定账号', $this->lastText(555), $command);
        }
    }

    public function testExpireShowsDateAndDaysLeft()
    {
        $expiredAt = time() + 10 * 86400 - 60;
        $this->createUser(['telegram_id' => 900001, 'plan_id' => 1, 'expired_at' => $expiredAt]);
        $this->sendCommand('/expire')->assertOk();
        $text = $this->lastText(900001);
        $this->assertStringContainsString(date('Y-m-d H:i', $expiredAt), $text);
        $this->assertStringContainsString('剩余天数：`10 天`', $text);
    }

    public function testExpireVariants()
    {
        $user = $this->createUser(['telegram_id' => 900001, 'plan_id' => 1, 'expired_at' => null]);
        $this->sendCommand('/expire');
        $this->assertStringContainsString('长期有效', $this->lastText());

        $user->expired_at = time() - 100;
        $user->save();
        $this->sendCommand('/expire');
        $this->assertStringContainsString('已过期', $this->lastText());

        $user->plan_id = null;
        $user->save();
        $this->sendCommand('/expire');
        $this->assertStringContainsString('没有订阅套餐', $this->lastText());
    }

    public function testSubSendsUrlInPrivateChatOnly()
    {
        $user = $this->createUser(['telegram_id' => 900001, 'token' => 'tok_abc_123']);
        $this->sendCommand('/sub')->assertOk();
        $text = $this->lastText(900001);
        $this->assertStringContainsString('token=tok_abc_123', $text, 'underscores must not be markdown-escaped');

        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->sendCommand('/sub', -100123, 'supergroup')->assertOk();
        $groupTexts = $this->sentTexts(-100123);
        $this->assertCount(1, $groupTexts);
        $this->assertStringNotContainsString($user->token, $groupTexts[0]);
        $this->assertStringContainsString('私聊', $groupTexts[0]);
    }

    public function testRemindTogglesTelegramExpireReminder()
    {
        config(['v2board.notify_telegram_remind_enable' => 1]);
        $user = $this->createUser(['telegram_id' => 900001]);

        $this->sendCommand('/remind on')->assertOk();
        $this->assertStringContainsString('已开启', $this->lastText());
        $this->assertSame(1, NotifyPref::find($user->id)->remind_expire_telegram);

        $this->sendCommand('/remind');
        $this->assertStringContainsString('到期续费提醒：已开启', $this->lastText());

        $this->sendCommand('/remind OFF');
        $this->assertSame(0, NotifyPref::find($user->id)->remind_expire_telegram);
        $this->sendCommand('/remind');
        $this->assertStringContainsString('到期续费提醒：已关闭', $this->lastText());
    }

    public function testRemindRefusedWhenFeatureDisabled()
    {
        $user = $this->createUser(['telegram_id' => 900001]);
        $this->sendCommand('/remind on');
        $this->assertStringContainsString('暂未开启', $this->lastText());
        $this->assertNull(NotifyPref::find($user->id));
    }

    public function testCheckinTrafficOncePerDay()
    {
        config([
            'v2board.notify_checkin_enable' => 1,
            'v2board.notify_checkin_reward_type' => 'traffic',
            'v2board.notify_checkin_min' => 100,
            'v2board.notify_checkin_max' => 200,
        ]);
        Event::fake(['ext.balance.changed']);
        $user = $this->createUser(['telegram_id' => 900001, 'transfer_enable' => 1024 ** 3]);

        $this->sendCommand('/checkin')->assertOk();
        $this->assertStringContainsString('签到成功', $this->lastText());
        $log = CheckinLog::where('user_id', $user->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('traffic', $log->reward_type);
        $this->assertGreaterThanOrEqual(100, $log->amount);
        $this->assertLessThanOrEqual(200, $log->amount);
        $this->assertSame(1024 ** 3 + $log->amount * 1024 * 1024, (int)$user->fresh()->transfer_enable);

        $this->sendCommand('/checkin');
        $this->assertStringContainsString('今天已经签到过了', $this->lastText());
        $this->assertSame(1, CheckinLog::where('user_id', $user->id)->count());
        $this->assertSame(1024 ** 3 + $log->amount * 1024 * 1024, (int)$user->fresh()->transfer_enable);
        Event::assertNotDispatched('ext.balance.changed');
    }

    public function testCheckinBalanceFiresBalanceChanged()
    {
        config([
            'v2board.notify_checkin_enable' => 1,
            'v2board.notify_checkin_reward_type' => 'balance',
            'v2board.notify_checkin_min' => 50,
            'v2board.notify_checkin_max' => 50,
        ]);
        Event::fake(['ext.balance.changed']);
        $user = $this->createUser(['telegram_id' => 900001, 'balance' => 1000]);
        $this->sendCommand('/checkin')->assertOk();
        $this->assertStringContainsString('0.50 元余额', $this->lastText());
        $this->assertStringContainsString('当前余额：10.50 元', $this->lastText());
        $this->assertSame(1050, (int)$user->fresh()->balance);
        $log = CheckinLog::where('user_id', $user->id)->first();
        Event::assertDispatched('ext.balance.changed', function ($name, $payload) use ($user, $log) {
            $p = $payload[0];
            return $p['user_id'] === $user->id && $p['delta'] === 50 && $p['balance_after'] === 1050
                && $p['reason'] === 'checkin' && $p['ref_type'] === 'checkin' && $p['ref_id'] === $log->id
                && array_key_exists('operator_id', $p);
        });
    }

    public function testCheckinYesterdayDoesNotBlockToday()
    {
        config(['v2board.notify_checkin_enable' => 1, 'v2board.notify_checkin_reward_type' => 'traffic']);
        $user = $this->createUser(['telegram_id' => 900001]);
        CheckinLog::create(['user_id' => $user->id, 'day' => (int)date('Ymd', time() - 86400), 'reward_type' => 'traffic', 'amount' => 1, 'created_at' => time() - 86400]);
        $this->sendCommand('/checkin');
        $this->assertStringContainsString('签到成功', $this->lastText());
        $this->assertSame(2, CheckinLog::where('user_id', $user->id)->count());
    }

    public function testCheckinDisabledOrBanned()
    {
        $user = $this->createUser(['telegram_id' => 900001]);
        $this->sendCommand('/checkin');
        $this->assertStringContainsString('暂未开启签到', $this->lastText());

        config(['v2board.notify_checkin_enable' => 1]);
        $user->banned = 1;
        $user->save();
        $this->sendCommand('/checkin');
        $this->assertStringContainsString('封禁', $this->lastText());
        $this->assertSame(0, CheckinLog::where('user_id', $user->id)->count());
    }

    public function testHelpListsCommands()
    {
        $this->sendCommand('/help', -100500, 'group')->assertOk();
        $text = $this->lastText(-100500);
        foreach (['/bind', '/unbind', '/traffic', '/getlatesturl', '/expire', '/sub', '/remind', '/checkin', '/help'] as $command) {
            $this->assertStringContainsString($command . ' - ', $text);
        }
    }

    public function testCommandWithBotSuffix()
    {
        $this->createUser(['telegram_id' => 900001, 'plan_id' => 1, 'expired_at' => null]);
        $this->sendCommand('/expire@test_bot')->assertOk();
        $this->assertStringContainsString('长期有效', $this->lastText(900001));
    }

    public function testExistingCommandsStillWork()
    {
        $user = $this->createUser(['telegram_id' => 900001, 'transfer_enable' => 1024 ** 3, 'u' => 1024 ** 2, 'd' => 0]);
        $this->sendCommand('/traffic')->assertOk();
        $this->assertStringContainsString('计划流量', $this->lastText());
        $this->sendCommand('/getlatesturl')->assertOk();
        $this->assertStringContainsString('http://localhost', $this->lastText());
        $this->sendCommand('/unbind')->assertOk();
        $this->assertStringContainsString('解绑成功', $this->lastText());
        $this->assertNull($user->fresh()->telegram_id);
    }
}
