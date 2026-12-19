<?php

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/** Extension endpoints validate with $request->validate(): errors must be readable, not raw keys. */
class ValidationMessagesTest extends DatabaseTestCase
{
    public function testFieldErrorsAreTranslated()
    {
        config(['v2board.rate_limit_enable' => 0]);
        $admin = $this->createAdmin();
        $response = $this->postJson('/api/v1/' . $this->adminPath() . '/ext/webhook/save', [
            'name' => 'x', 'url' => 'https://hooks.example.com/x', 'secret' => 'short', 'events' => ['*'],
        ], $this->asUser($admin));
        $response->assertStatus(422);
        $error = $response->json('errors.secret.0');
        $this->assertSame('签名密钥 至少 16 个字符。', $error);
        $this->assertStringNotContainsString('validation.', json_encode($response->json('errors'), JSON_UNESCAPED_UNICODE));
    }

    public function testEnglishWhenRequested()
    {
        config(['v2board.rate_limit_enable' => 0]);
        $admin = $this->createAdmin();
        $response = $this->postJson('/api/v1/' . $this->adminPath() . '/ext/webhook/save', [
            'name' => 'x', 'url' => 'https://hooks.example.com/x', 'secret' => 'short', 'events' => ['*'],
        ], $this->asUser($admin) + ['content-language' => 'en-US']);
        $response->assertStatus(422);
        $this->assertSame('The secret must be at least 16 characters.', $response->json('errors.secret.0'));
    }
}
