<?php

namespace App\Ext\Nodes;

use App\Ext\Settings\NodesSettings;
use App\Services\TelegramService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends node alerts: Telegram private messages to admins (existing queue job)
 * and optionally one Telegram group/channel (Http facade, so tests can fake it).
 */
class NodeNotifier
{
    /** @return array channels the message was handed to */
    public function send(string $message): array
    {
        $sent = [];
        if (NodesSettings::on('node_alert_notify_admins') && config('v2board.telegram_bot_enable', 0)) {
            try {
                (new TelegramService())->sendMessageWithAdmin($message);
                $sent[] = 'admins';
            } catch (\Throwable $e) {
                Log::warning('node alert: admin notify failed: ' . $e->getMessage());
            }
        }
        $chatId = trim((string)NodesSettings::value('node_alert_telegram_chat_id'));
        $token = (string)config('v2board.telegram_bot_token', '');
        if ($chatId !== '' && $token !== '') {
            try {
                $response = Http::timeout(10)->asForm()->post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                    'chat_id' => $chatId,
                    'text' => $message,
                    'disable_web_page_preview' => 'true',
                ]);
                if ($response->successful() && $response->json('ok')) {
                    $sent[] = 'chat';
                } else {
                    Log::warning('node alert: telegram chat notify failed: HTTP ' . $response->status());
                }
            } catch (\Throwable $e) {
                // the URL (and so the cURL error) contains the bot token
                Log::warning('node alert: telegram chat notify failed: ' . str_replace($token, '***', $e->getMessage()));
            }
        }
        return $sent;
    }
}
