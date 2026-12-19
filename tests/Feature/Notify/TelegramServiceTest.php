<?php

namespace Tests\Feature\Notify;

use App\Services\TelegramService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\DatabaseTestCase;

/** TelegramService goes through the Laravel Http client (fakeable). */
class TelegramServiceTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.telegram_bot_token' => '42:abc']);
    }

    public function testSendMessageCallsBotApi()
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        (new TelegramService())->sendMessage(77, 'hello_world', 'markdown');
        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $q);
            return strpos($request->url(), 'https://api.telegram.org/bot42:abc/sendMessage?') === 0
                && $q['chat_id'] === '77' && $q['text'] === 'hello\_world' && $q['parse_mode'] === 'markdown';
        });
    }

    public function testGetMeReturnsObject()
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'my_bot']])]);
        $this->assertSame('my_bot', (new TelegramService())->getMe()->result->username);
    }

    public function testApiErrorAborts()
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);
        try {
            (new TelegramService())->sendMessage(1, 'x');
            $this->fail('expected abort');
        } catch (HttpException $e) {
            $this->assertSame('来自TG的错误：Bad Request: chat not found', $e->getMessage());
        }
    }

    public function testConnectionFailureAborts()
    {
        Http::fake(function () {
            throw new ConnectionException('down');
        });
        try {
            (new TelegramService())->sendMessage(1, 'x');
            $this->fail('expected abort');
        } catch (HttpException $e) {
            $this->assertSame('请求失败', $e->getMessage());
        }
    }
}
