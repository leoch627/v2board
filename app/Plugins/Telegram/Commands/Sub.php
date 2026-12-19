<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;
use App\Utils\Helper;

class Sub extends Telegram {
    public $command = '/sub';
    public $description = '获取订阅地址（仅私聊）';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        if (!$message->is_private) {
            // never post a subscription URL into a group
            $telegramService->sendMessage($message->chat_id, '为保护您的订阅地址，请在与机器人的私聊中使用 /sub');
            return;
        }
        $user = User::where('telegram_id', $message->chat_id)->first();
        if (!$user) {
            $telegramService->sendMessage($message->chat_id, '没有查询到您的用户信息，请先绑定账号', 'markdown');
            return;
        }
        $url = Helper::getSubscribeUrl($user->token);
        // plain text: markdown escaping would corrupt "_" in the URL
        $telegramService->sendMessage($message->chat_id, "🔗您的订阅地址：\n{$url}\n\n请勿泄露给他人。如已泄露，请在网站中重置订阅。");
    }
}
