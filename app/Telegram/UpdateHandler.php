<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;

/**
 * Decides what to do with an update. Knows nothing about where it came from:
 * webhook, long polling or the simulator.
 */
final class UpdateHandler
{
    public function __construct(private readonly BotApi $bot) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        if (is_string(data_get($update, 'callback_query.id'))) {
            $this->answerCallback((string) data_get($update, 'callback_query.id'));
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
