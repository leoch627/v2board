<?php

namespace App\Plugins\Telegram\Commands;

use App\Ext\Notify\CheckinException;
use App\Ext\Notify\CheckinService;
use App\Models\User;
use App\Plugins\Telegram\Telegram;
use App\Utils\Helper;

class Checkin extends Telegram {
    public $command = '/checkin';
    public $description = '每日签到领取奖励';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        if (!$message->is_private) return;
        if (!CheckinService::enabled()) {
            $telegramService->sendMessage($message->chat_id, '本站暂未开启签到');
            return;
        }
        $user = User::where('telegram_id', $message->chat_id)->first();
        if (!$user) {
            $telegramService->sendMessage($message->chat_id, '没有查询到您的用户信息，请先绑定账号', 'markdown');
            return;
        }
        try {
            $result = (new CheckinService())->checkin($user);
        } catch (CheckinException $e) {
            $telegramService->sendMessage($message->chat_id, $e->getMessage());
            return;
        }
        if ($result['reward_type'] === 'balance') {
            $reward = sprintf('%.2f 元余额', $result['amount'] / 100);
            $after = sprintf("\n当前余额：%.2f 元", $result['balance_after'] / 100);
        } else {
            $reward = $result['amount'] . ' MB 流量';
            $after = "\n当前总流量：" . Helper::trafficConvert($result['transfer_enable']);
        }
        $telegramService->sendMessage($message->chat_id, "✅签到成功，获得 {$reward}{$after}");
    }
}
