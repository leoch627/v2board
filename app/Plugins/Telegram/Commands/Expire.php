<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;

class Expire extends Telegram {
    public $command = '/expire';
    public $description = '查询订阅到期时间';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        if (!$message->is_private) return;
        $user = User::where('telegram_id', $message->chat_id)->first();
        if (!$user) {
            $telegramService->sendMessage($message->chat_id, '没有查询到您的用户信息，请先绑定账号', 'markdown');
            return;
        }
        if (!$user->plan_id) {
            $telegramService->sendMessage($message->chat_id, "📅到期查询\n———————————————\n您当前没有订阅套餐", 'markdown');
            return;
        }
        if ($user->expired_at === NULL) {
            $telegramService->sendMessage($message->chat_id, "📅到期查询\n———————————————\n到期时间：`长期有效`", 'markdown');
            return;
        }
        $expiredAt = (int)$user->expired_at;
        $date = date('Y-m-d H:i', $expiredAt);
        if ($expiredAt <= time()) {
            $text = "📅到期查询\n———————————————\n到期时间：`{$date}`\n状态：`已过期`";
        } else {
            $days = (int)ceil(($expiredAt - time()) / 86400);
            $text = "📅到期查询\n———————————————\n到期时间：`{$date}`\n剩余天数：`{$days} 天`";
        }
        $telegramService->sendMessage($message->chat_id, $text, 'markdown');
    }
}
