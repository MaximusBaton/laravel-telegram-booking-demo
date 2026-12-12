<?php

namespace App\Simulator;

use App\Models\FakeBotCall;

/**
 * The bot's messages in a chat as Telegram shows them: what was sent, with the latest edit applied.
 */
final class ChatLog
{
    /**
     * @return list<array{message_id: int, at: string, date: int, html: string, edited: bool, buttons: list<list<array{text: string, data: string}>>}>
     */
    public function botMessages(int $chatId): array
    {
        $edits = [];

        foreach (FakeBotCall::query()->where('method', 'editMessageText')->where('params->chat_id', $chatId)->orderBy('id')->get() as $edit) {
            $edits[(int) $edit->params['message_id']] = $edit;
        }

        $messages = [];

        foreach (FakeBotCall::query()->where('method', 'sendMessage')->where('params->chat_id', $chatId)->orderBy('id')->get() as $sent) {
            $current = $edits[$sent->id] ?? $sent;

            $messages[] = [
                'message_id' => $sent->id,
                'at' => $sent->created_at->format('Y-m-d H:i:s.u'),
                'date' => $sent->created_at->getTimestamp(),
                'html' => (string) ($current->params['text'] ?? ''),
                'edited' => $current !== $sent,
                'buttons' => self::buttons($current->params['reply_markup'] ?? null),
            ];
        }

        return $messages;
    }

    /**
     * @return array{message_id: int, at: string, date: int, html: string, edited: bool, buttons: list<list<array{text: string, data: string}>>}|null
     */
    public function message(int $chatId, int $messageId): ?array
    {
        foreach ($this->botMessages($chatId) as $message) {
            if ($message['message_id'] === $messageId) {
                return $message;
            }
        }

        return null;
    }

    /**
     * @return list<list<array{text: string, data: string}>>
     */
    private static function buttons(mixed $markup): array
    {
        $rows = [];

        foreach ((array) data_get($markup, 'inline_keyboard', []) as $row) {
            $buttons = [];

            foreach ((array) $row as $button) {
                $buttons[] = ['text' => (string) data_get($button, 'text'), 'data' => (string) data_get($button, 'callback_data')];
            }

            $rows[] = $buttons;
        }

        return $rows;
    }
}
