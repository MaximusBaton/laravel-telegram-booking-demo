<?php

namespace App\Telegram;

use App\Models\FakeBotCall;
use App\Telegram\Exceptions\TelegramException;

/**
 * TELEGRAM_DRIVER=fake: no network. Every call is recorded and answered the way Telegram would answer.
 */
final class FakeBotApi implements BotApi
{
    public const BOT_ID = 7000000001;

    public function getMe(): array
    {
        $this->record('getMe');

        return [
            'id' => self::BOT_ID,
            'is_bot' => true,
            'first_name' => 'Sample Studio Bot',
            'username' => (string) config('telegram.bot_username'),
        ];
    }

    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array
    {
        // The simulator posts updates to the webhook; there is nothing to poll.
        return [];
    }

    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void
    {
        $this->record('setWebhook', ['url' => $url, 'allowed_updates' => $allowedUpdates]);
    }

    public function deleteWebhook(): void
    {
        $this->record('deleteWebhook');
    }

    public function getWebhookInfo(): array
    {
        return ['url' => '', 'pending_update_count' => 0];
    }

    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array
    {
        $call = $this->record('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup,
        ]);

        return [
            'message_id' => $call->id,
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'date' => now()->timestamp,
            'text' => $html,
        ];
    }

    public function editMessageText(int $chatId, int $messageId, string $html, ?array $replyMarkup = null): void
    {
        // Message IDs are the IDs of recorded sendMessage calls. Like Telegram, refuse to edit a message
        // this bot never sent to this chat.
        $sent = FakeBotCall::query()
            ->whereKey($messageId)
            ->where('method', 'sendMessage')
            ->where('params->chat_id', $chatId)
            ->exists();

        if (! $sent) {
            throw TelegramException::fromError('editMessageText', 400, 'Bad Request: message to edit not found');
        }

        $this->record('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup,
        ]);
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): void
    {
        $this->record('answerCallbackQuery', ['callback_query_id' => $callbackQueryId, 'text' => $text, 'show_alert' => $showAlert]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function record(string $method, array $params = []): FakeBotCall
    {
        return FakeBotCall::query()->create(['method' => $method, 'params' => $params]);
    }
}
