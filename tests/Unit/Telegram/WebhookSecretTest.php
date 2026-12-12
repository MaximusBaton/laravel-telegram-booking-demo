<?php

namespace Tests\Unit\Telegram;

use App\Telegram\WebhookSecret;
use Tests\TestCase;

class WebhookSecretTest extends TestCase
{
    public function test_configured_secret_is_used(): void
    {
        config(['telegram.webhook_secret' => 'configured-secret']);

        $this->assertSame('configured-secret', WebhookSecret::value());
    }

    public function test_without_configured_secret_each_app_key_gets_its_own(): void
    {
        config(['telegram.webhook_secret' => '', 'app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $first = WebhookSecret::value();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $second = WebhookSecret::value();

        $this->assertNotSame($first, $second);
        // Telegram accepts 1-256 characters of A-Z, a-z, 0-9, _ and -.
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,256}$/', $first);
    }
}
