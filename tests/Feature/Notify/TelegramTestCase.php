<?php

namespace Tests\Feature\Notify;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

abstract class TelegramTestCase extends DatabaseTestCase
{
    const BOT_TOKEN = '123456:test-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.telegram_bot_enable' => 1,
            'v2board.telegram_bot_token' => self::BOT_TOKEN,
            'v2board.app_name' => 'TestBoard',
        ]);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'test_bot']]),
            '*' => Http::response('unexpected', 500),
        ]);
    }

    /** Simulates Telegram calling the bot webhook with a text message. */
    protected function sendCommand(string $text, int $chatId = 900001, string $chatType = 'private')
    {
        return $this->postJson('/api/v1/guest/telegram/webhook?access_token=' . md5(self::BOT_TOKEN), [
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'text' => $text,
                'chat' => ['id' => $chatId, 'type' => $chatType],
            ],
        ]);
    }

    /** @return string[] texts of all sendMessage calls made to Telegram */
    protected function sentTexts(int $chatId = null): array
    {
        $texts = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            if (strpos($request->url(), 'api.telegram.org/bot' . self::BOT_TOKEN . '/sendMessage') === false) continue;
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            if ($chatId !== null && (int)($query['chat_id'] ?? 0) !== $chatId) continue;
            $texts[] = $query['text'] ?? '';
        }
        return $texts;
    }

    protected function lastText(int $chatId = null): string
    {
        $texts = $this->sentTexts($chatId);
        $this->assertNotEmpty($texts, 'no Telegram message was sent');
        return end($texts);
    }
}
