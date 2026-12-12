<?php

namespace App\Telegram;

use App\Bot\Conversation;
use App\Telegram\Exceptions\TelegramException;

/**
 * Decides what to do with an update. Knows nothing about where it came from:
 * webhook, long polling or the simulator.
 */
final class UpdateHandler
{
    public function __construct(
        private readonly BotApi $bot,
        private readonly Conversation $conversation,
    ) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;

        // The bot talks to clients in private chats only. The studio's chat only receives messages.
        if (is_array($message) && data_get($message, 'chat.type') === 'private') {
            $this->conversation->onMessage($message);
        } elseif (is_array($callback)) {
            $chatType = data_get($callback, 'message.chat.type');

            if ($chatType === null || $chatType === 'private') {
                $this->conversation->onCallback($callback);
            } elseif (is_string($callback['id'] ?? null)) {
                $this->answerCallback($callback['id']);
            }
        }
    }

    /**
     * Every button press gets an answer, or the button keeps spinning.
     */
    private function answerCallback(string $id): void
    {
        try {
            $this->bot->answerCallbackQuery($id);
        } catch (TelegramException) {
            // Nothing to do: the press is too old to answer.
        }
    }
}
