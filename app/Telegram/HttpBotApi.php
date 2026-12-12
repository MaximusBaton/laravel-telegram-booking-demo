<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * The real Telegram Bot API over HTTPS.
 */
final class HttpBotApi implements BotApi
{
    private const TIMEOUT = 10;

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $apiUrl = 'https://api.telegram.org',
    ) {
        if ($token === '') {
            throw new InvalidArgumentException('TELEGRAM_BOT_TOKEN is not set.');
        }
    }

    public function getMe(): array
    {
        return $this->callForArray('getMe');
    }

    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array
    {
        $updates = $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => $allowedUpdates,
        ], httpTimeout: $timeout + self::TIMEOUT);

        if (! is_array($updates) || ! array_is_list($updates)) {
            throw new TelegramException('getUpdates', 0, 'Unexpected result');
        }

        /** @var list<array<string, mixed>> $updates */
        return $updates;
    }

    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void
    {
        $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
        ]);
    }

    public function deleteWebhook(): void
    {
        $this->call('deleteWebhook');
    }

    public function getWebhookInfo(): array
    {
        return $this->callForArray('getWebhookInfo');
    }

    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];

        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }

        return $this->callForArray('sendMessage', $params);
    }

    public function editMessageText(int $chatId, int $messageId, string $html, ?array $replyMarkup = null): void
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            // An empty keyboard removes the buttons.
            'reply_markup' => $replyMarkup ?? ['inline_keyboard' => []],
        ];

        try {
            $this->call('editMessageText', $params);
        } catch (TelegramException $e) {
            // A second press on the same button asks for the content the message already has.
            if ($e->errorCode !== 400 || ! str_contains($e->description, 'message is not modified')) {
                throw $e;
            }
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): void
    {
        $params = ['callback_query_id' => $callbackQueryId];

        if ($text !== null) {
            $params['text'] = $text;
            $params['show_alert'] = $showAlert;
        }

        $this->call('answerCallbackQuery', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callForArray(string $method, array $params = []): array
    {
        $result = $this->call($method, $params);

        if (! is_array($result)) {
            throw new TelegramException($method, 0, 'Unexpected result');
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function call(string $method, array $params = [], int $httpTimeout = self::TIMEOUT): mixed
    {
        try {
            $response = Http::acceptJson()
                ->timeout($httpTimeout)
                ->connectTimeout(5)
                // Encoded as an object: with no parameters the body is {}, not [].
                ->withBody(json_encode((object) $params, JSON_THROW_ON_ERROR), 'application/json')
                ->post("{$this->apiUrl}/bot{$this->token}/{$method}");
        } catch (ConnectionException|TransferException $e) {
            // The original exception is not chained: its message and request contain the token in the URL.
            throw new TelegramUnavailableException($method, 0, $this->redact($e->getMessage()));
        }

        $body = $response->json();

        if (is_array($body) && ($body['ok'] ?? null) === true) {
            return $body['result'] ?? null;
        }

        $errorCode = is_array($body) && is_int($body['error_code'] ?? null) ? $body['error_code'] : $response->status();
        $description = is_array($body) && is_string($body['description'] ?? null) ? $body['description'] : 'HTTP '.$response->status();
        /** @var array<string, mixed> $parameters */
        $parameters = is_array($body) && is_array($body['parameters'] ?? null) ? $body['parameters'] : [];

        throw TelegramException::fromError($method, $errorCode, $this->redact($description), $parameters);
    }

    private function redact(string $text): string
    {
        return str_replace([$this->token, rawurlencode($this->token)], '[bot-token]', $text);
    }
}
