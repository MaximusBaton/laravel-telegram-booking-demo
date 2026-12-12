<?php

namespace Tests\Feature\Telegram;

use App\Telegram\BotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
    }

    public function test_webhook_is_set_with_the_secret_and_allowed_updates(): void
    {
        Http::fake(['*/setWebhook' => Http::response(['ok' => true, 'result' => true, 'description' => 'Webhook was set'])]);

        $this->runCommand('telegram:webhook', ['action' => 'set', '--url' => 'https://bot.example.com/api/telegram/webhook'])
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request['url'] === 'https://bot.example.com/api/telegram/webhook'
            && $request['secret_token'] === 'test-webhook-secret'
            && $request['allowed_updates'] === ['message', 'callback_query']);
    }

    public function test_webhook_needs_https(): void
    {
        $this->runCommand('telegram:webhook', ['action' => 'set', '--url' => 'http://bot.example.com/api/telegram/webhook'])
            ->expectsOutputToContain('HTTPS')
            ->assertFailed();

        Http::assertNothingSent();
    }
}
