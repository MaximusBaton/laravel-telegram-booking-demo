<?php

namespace Tests\Support;

/**
 * Updates in the format Telegram sends them.
 */
trait TelegramUpdates
{
    /**
     * @return array<string, mixed>
     */
    protected function privateMessage(int $updateId, int $userId, string $text, string $firstName = 'Anna'): array
    {
        $user = ['id' => $userId, 'is_bot' => false, 'first_name' => $firstName, 'language_code' => 'en'];

        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => $user,
                'chat' => ['id' => $userId, 'first_name' => $firstName, 'type' => 'private'],
                'date' => 1765540800,
                'text' => $text,
            ],
        ];
    }

    /**
     * A press on an inline button under the bot's message $messageId.
     *
     * @return array<string, mixed>
     */
    protected function callbackQuery(int $updateId, int $userId, int $messageId, string $data, string $firstName = 'Anna'): array
    {
        $user = ['id' => $userId, 'is_bot' => false, 'first_name' => $firstName, 'language_code' => 'en'];

        return [
            'update_id' => $updateId,
            'callback_query' => [
                'id' => 'cb-'.$updateId,
                'from' => $user,
                'message' => [
                    'message_id' => $messageId,
                    'from' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Sample Studio Bot'],
                    'chat' => ['id' => $userId, 'first_name' => $firstName, 'type' => 'private'],
                    'date' => 1765540800,
                    'text' => 'Choose a service',
                ],
                'chat_instance' => '-1234567890',
                'data' => $data,
            ],
        ];
    }
}
