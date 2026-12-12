<?php

namespace Tests\Support;

use App\Models\FakeBotCall;
use Illuminate\Support\Collection;

/**
 * Reads what the fake driver recorded.
 */
trait BotCalls
{
    /**
     * @return Collection<int, FakeBotCall>
     */
    protected function botCalls(string $method, ?int $chatId = null): Collection
    {
        return FakeBotCall::query()
            ->where('method', $method)
            ->orderBy('id')
            ->get()
            ->filter(fn (FakeBotCall $call) => $chatId === null || $call->params['chat_id'] === $chatId)
            ->values();
    }

    /**
     * @return list<string>
     */
    protected function messagesTo(int $chatId): array
    {
        return array_values($this->botCalls('sendMessage', $chatId)->map(fn (FakeBotCall $call) => (string) $call->params['text'])->all());
    }

    /**
     * Button labels of the last message sent to the chat.
     *
     * @return list<string>
     */
    protected function lastButtonsTo(int $chatId): array
    {
        $call = $this->botCalls('sendMessage', $chatId)->last();
        /** @var list<list<array{text: string}>> $rows */
        $rows = $call->params['reply_markup']['inline_keyboard'] ?? [];

        return array_merge([], ...array_map(fn (array $row) => array_column($row, 'text'), $rows));
    }
}
