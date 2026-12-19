<?php

namespace App\Console\Commands;

use App\Ext\Notify\TelegramReminder;
use Illuminate\Console\Command;

/**
 * Telegram channel of the expiry / traffic reminders (area: notify).
 * Runs daily next to send:remindMail (see App\Console\Kernel, "// notify").
 */
class NotifyRemindTelegram extends Command
{
    protected $signature = 'notify:remindTelegram';

    protected $description = '通过 Telegram 机器人发送到期/流量提醒';

    public function handle()
    {
        $sent = (new TelegramReminder())->run();
        $this->info("expire: {$sent['expire']}, traffic: {$sent['traffic']}");
        return 0;
    }
}
