<?php

namespace App\Plugins\Telegram\Commands;

use App\Plugins\Telegram\Telegram;

class Help extends Telegram {
    public $command = '/help';
    public $description = '查看可用命令';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        $commands = $telegramService->discoverCommands(base_path('app/Plugins/Telegram/Commands'));
        usort($commands, function ($a, $b) {
            return strcmp($a['command'], $b['command']);
        });
        $lines = [config('v2board.app_name', 'V2Board') . ' 机器人可用命令：'];
        foreach ($commands as $command) {
            $lines[] = $command['command'] . ' - ' . $command['description'];
        }
        $lines[] = '';
        $lines[] = '绑定：私聊发送 /bind 订阅地址';
        $telegramService->sendMessage($message->chat_id, implode("\n", $lines));
    }
}
