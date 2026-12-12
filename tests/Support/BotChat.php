<?php

namespace Tests\Support;

use App\Models\FakeBotCall;
use PHPUnit\Framework\Assert;

/**
 * Talking to the bot through the webhook, the way Telegram does, and reading what it shows.
 * The test queue is synchronous, so every update is handled before the request returns.
 */
trait BotChat
{
    private int $lastUpdateId = 1000;

    protected function sendText(int $userId, string $text, string $firstName = 'Anna'): void
    {
        $this->postTelegram($this->privateMessage(++$this->lastUpdateId, $userId, $text, $firstName));
    }

    /**
     * Presses the button with this label on the latest screen in the chat.
     */
    protected function press(int $userId, string $label, string $firstName = 'Anna'): void
    {
        $screen = $this->screen($userId);
        Assert::assertArrayHasKey($label, $screen['buttons'], "No \"{$label}\" button. Buttons: ".implode(' | ', array_keys($screen['buttons'])));

        $this->pressData($userId, $screen['message_id'], $screen['buttons'][$label], $firstName);
    }

    /**
     * A press with any data on any message: an old one, a deleted one, or a forged one.
     */
    protected function pressData(int $userId, int $messageId, string $data, string $firstName = 'Anna'): void
    {
        $this->postTelegram($this->callbackQuery(++$this->lastUpdateId, $userId, $messageId, $data, $firstName));
    }

    /**
     * The message in the chat that changed last: its ID, text and buttons (label => data).
     *
     * @return array{message_id: int, text: string, buttons: array<string, string>}
     */
    protected function screen(int $chatId): array
    {
        $call = FakeBotCall::query()
            ->whereIn('method', ['sendMessage', 'editMessageText'])
            ->where('params->chat_id', $chatId)
            ->orderByDesc('id')
            ->first();

        Assert::assertNotNull($call, "Nothing was shown in chat {$chatId}.");

        $buttons = [];

        foreach ($call->params['reply_markup']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $buttons[$button['text']] = $button['callback_data'];
            }
        }

        return [
            'message_id' => $call->method === 'sendMessage' ? $call->id : (int) $call->params['message_id'],
            'text' => (string) $call->params['text'],
            'buttons' => $buttons,
        ];
    }

    /**
     * The short answer to the latest button press, or null if it was answered without text.
     */
    protected function lastToast(): ?string
    {
        $call = FakeBotCall::query()->where('method', 'answerCallbackQuery')->orderByDesc('id')->first();
        Assert::assertNotNull($call, 'No button press was answered.');

        return $call->params['text'];
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function postTelegram(array $update): void
    {
        $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->assertOk();
    }
}
