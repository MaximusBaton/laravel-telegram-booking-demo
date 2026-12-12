<?php

namespace Tests\Support;

use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\FakeBotApi;

/**
 * The fake driver with Telegram down for editing messages while $editsFail is set.
 */
final class FlakyBotApi implements BotApi
{
    public bool $editsFail = true;

    private readonly FakeBotApi $fake;

    public function __construct()
    {
        $this->fake = new FakeBotApi;
    }

    public function getMe(): array
    {
        return $this->fake->getMe();
    }

    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array
    {
        return $this->fake->getUpdates($offset, $timeout, $allowedUpdates);
    }

    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void
    {
        $this->fake->setWebhook($url, $secretToken, $allowedUpdates);
    }

    public function deleteWebhook(): void
    {
        $this->fake->deleteWebhook();
    }

    public function getWebhookInfo(): array
    {
        return $this->fake->getWebhookInfo();
    }

    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array
    {
        return $this->fake->sendMessage($chatId, $html, $replyMarkup);
    }

    public function editMessageText(int $chatId, int $messageId, string $html, ?array $replyMarkup = null): void
    {
        if ($this->editsFail) {
            throw new TelegramUnavailableException('editMessageText', 502, 'Bad Gateway');
        }

        $this->fake->editMessageText($chatId, $messageId, $html, $replyMarkup);
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): void
    {
        $this->fake->answerCallbackQuery($callbackQueryId, $text, $showAlert);
    }
}
