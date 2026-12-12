<?php

namespace App\Simulator;

use App\Bot\Format;
use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\FakeBotCall;
use App\Models\SimulatedUpdate;
use App\Models\StudioSettings;

/**
 * What the simulator page shows for one persona.
 */
final class SimulatorState
{
    public function __construct(private readonly ChatLog $chatLog) {}

    /**
     * @return array<string, mixed>
     */
    public function for(string $persona): array
    {
        $user = Personas::get($persona);
        $settings = StudioSettings::current();
        $annasBooking = SimulatedTelegram::annasBooking();

        return [
            'persona' => ['key' => $persona, 'name' => $user['first_name']],
            'chat' => $this->chat($user['id']),
            'toast' => $this->toast($user['id']),
            'bookings' => $this->bookings($user['id']),
            'studio' => $settings->notification_chat_id === null ? null : [
                'title' => $settings->name.' · team',
                'messages' => array_map(
                    fn (array $message) => ['at' => $message['at'], 'html' => $message['html']],
                    $this->chatLog->botMessages($settings->notification_chat_id),
                ),
            ],
            'annas_time' => $annasBooking === null ? null : Format::when($annasBooking->starts_at).' with '.$annasBooking->specialist->name,
            'steps' => $this->steps(),
        ];
    }

    /**
     * Your messages and the bot's, in order. Bot messages are HTML; the page keeps only safe tags.
     *
     * @return list<array<string, mixed>>
     */
    private function chat(int $userId): array
    {
        $items = [];

        foreach (SimulatedUpdate::query()->where('user_id', $userId)->where('type', 'message')->orderBy('id')->get() as $update) {
            $items[] = [
                'at' => $update->created_at->format('Y-m-d H:i:s.u'),
                'from' => 'you',
                'text' => (string) data_get($update->payload, 'message.text'),
            ];
        }

        foreach ($this->chatLog->botMessages($userId) as $message) {
            $items[] = ['from' => 'bot'] + $message;
        }

        usort($items, fn (array $a, array $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $items;
    }

    /**
     * The bot's latest answer to one of your taps, shown on top of the chat as Telegram does.
     *
     * @return array{id: int, text: string, alert: bool}|null
     */
    private function toast(int $userId): ?array
    {
        $callbackIds = SimulatedUpdate::query()
            ->where('user_id', $userId)
            ->where('type', 'callback_query')
            ->pluck('id')
            ->map(fn (int $id) => SimulatedTelegram::callbackId($id))
            ->all();

        $answer = $callbackIds === [] ? null : FakeBotCall::query()
            ->where('method', 'answerCallbackQuery')
            ->whereIn('params->callback_query_id', $callbackIds)
            ->orderByDesc('id')
            ->first();

        if ($answer === null || ! is_string($answer->params['text'] ?? null)) {
            return null;
        }

        return ['id' => $answer->id, 'text' => $answer->params['text'], 'alert' => (bool) ($answer->params['show_alert'] ?? false)];
    }

    /**
     * The persona's upcoming bookings as the bot's database sees them.
     *
     * @return list<array<string, mixed>>
     */
    private function bookings(int $userId): array
    {
        $client = Client::query()->where('telegram_id', $userId)->first();

        if ($client === null) {
            return [];
        }

        return array_values(Booking::query()
            ->upcoming()
            ->where('client_id', $client->id)
            ->with('specialist')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'what' => $booking->service_name.' with '.$booking->specialist->name,
                'when' => Format::when($booking->starts_at),
                'confirmed' => $booking->client_confirmed_at !== null,
            ])
            ->all());
    }

    /**
     * Which steps of "Try this" are done.
     *
     * @return list<bool>
     */
    private function steps(): array
    {
        $anna = Client::query()->where('telegram_id', Personas::ALL['anna']['id'])->value('id');
        $annaDid = fn (EventType $type) => $anna !== null && EventLog::query()
            ->where('client_id', $anna)
            ->where('type', $type)
            ->where('actor', Actor::Client)
            ->exists();

        return [
            $annaDid(EventType::BookingCreated),
            SimulatedUpdate::query()
                ->whereIn('user_id', [Personas::ALL['alex']['id'], Personas::ALL['maria']['id']])
                ->where('type', 'callback_query')
                ->where('payload->callback_query->message->date', 0)
                ->exists(),
            $annaDid(EventType::ClientConfirmed),
            $annaDid(EventType::BookingRescheduled),
            $annaDid(EventType::BookingCancelled),
        ];
    }
}
