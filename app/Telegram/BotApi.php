<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;

/**
 * The Telegram Bot API methods this app uses.
 *
 * Messages are sent with parse_mode HTML: callers escape user-supplied text.
 *
 * @throws TelegramException from every method
 */
interface BotApi
{
    /**
     * @return array<string, mixed>
     */
    public function getMe(): array;

    /**
     * @param  list<string>  $allowedUpdates
     * @return list<array<string, mixed>>
     */
    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array;

    /**
     * @param  list<string>  $allowedUpdates
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void;

    public function deleteWebhook(): void;

    /**
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array;

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array<string, mixed> The sent message
     */
    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array;

    /**
     * Replaces the text and buttons of a message the bot sent. Sending the same content again is not an error.
     *
     * @param  array<string, mixed>|null  $replyMarkup  Null removes the buttons
     */
    public function editMessageText(int $chatId, int $messageId, string $html, ?array $replyMarkup = null): void;

    /**
     * Must follow every button press, or the button keeps spinning. With $showAlert the text opens a dialog.
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): void;
}
