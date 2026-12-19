<?php

namespace App\Plugins\Telegram\Commands;

use App\Ext\Notify\NotifyPrefService;
use App\Models\User;
use App\Plugins\Telegram\Telegram;

class Remind extends Telegram {
    public $command = '/remind';
    public $description = '开启或关闭到期续费提醒：/remind on|off';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        if (!$message->is_private) return;
        $user = User::where('telegram_id', $message->chat_id)->first();
        if (!$user) {
            $telegramService->sendMessage($message->chat_id, '没有查询到您的用户信息，请先绑定账号', 'markdown');
            return;
        }
        if (!NotifyPrefService::telegramAvailable()) {
            $telegramService->sendMessage($message->chat_id, '本站暂未开启 Telegram 提醒');
            return;
        }
        $arg = strtolower(trim($message->args[0] ?? ''));
        if (in_array($arg, ['on', 'off'], true)) {
            NotifyPrefService::update($user, ['remind_expire_telegram' => $arg === 'on']);
            $text = $arg === 'on'
                ? '已开启到期续费提醒，服务到期前 24 小时内将通过机器人提醒您'
                : '已关闭到期续费提醒';
            $telegramService->sendMessage($message->chat_id, $text);
            return;
        }
        $prefs = NotifyPrefService::get($user);
        $state = $prefs['remind_expire_telegram'] ? '已开启' : '已关闭';
        $telegramService->sendMessage($message->chat_id, "到期续费提醒：{$state}\n使用 /remind on 开启，/remind off 关闭");
    }
}
