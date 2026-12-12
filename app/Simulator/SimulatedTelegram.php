<?php

namespace App\Simulator;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\SimulatedUpdate;
use App\Telegram\FakeBotApi;
use App\Telegram\WebhookSecret;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Plays Telegram for TELEGRAM_DRIVER=fake. It sends updates to the bot's webhook, with the secret,
 * in the format Telegram uses, for the three fictional people only.
 */
final class SimulatedTelegram
{
    public function __construct(private readonly ChatLog $chatLog) {}

    public function sendMessage(string $persona, string $text): void
    {
        $user = Personas::get($persona);
        $message = [
            'from' => self::from($user),
            'chat' => self::privateChat($user),
            'date' => CarbonImmutable::now()->getTimestamp(),
            'text' => $text,
        ];

        if (preg_match('~^/\S+~', $text, $command) === 1) {
            $message['entities'] = [['offset' => 0, 'length' => mb_strlen($command[0]), 'type' => 'bot_command']];
        }

        $this->deliver($user['id'], 'message', $message);
    }

    /**
     * A tap on a button of a bot message. As in Telegram, only a button the message shows now can be tapped.
     */
    public function press(string $persona, int $messageId, string $data): void
    {
        $user = Personas::get($persona);
        $message = $this->chatLog->message($user['id'], $messageId) ?? throw new SimulatorException('This message is gone.');
        $offered = in_array($data, array_column(array_merge([], ...$message['buttons']), 'data'), true);

        if (! $offered) {
            throw new SimulatorException('This button is no longer there.');
        }

        $this->deliver($user['id'], 'callback_query', [
            'from' => self::from($user),
            'message' => [
                'message_id' => $messageId,
                'from' => self::bot(),
                'chat' => self::privateChat($user),
                'date' => $message['date'],
                'text' => html_entity_decode(strip_tags($message['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ],
            'chat_instance' => (string) $user['id'],
            'data' => $data,
        ]);
    }

    /**
     * Alex or Maria taps the time Anna booked, as if on an old message they still have (B02).
     */
    public function tryAnnasTime(string $persona): void
    {
        if ($persona === 'anna') {
            throw new SimulatorException('Switch to Alex or Maria to try Anna\'s time.');
        }

        $user = Personas::get($persona);
        $booking = self::annasBooking() ?? throw new SimulatorException('Anna has no upcoming booking. As Anna, book a time first.');

        $this->deliver($user['id'], 'callback_query', [
            'from' => self::from($user),
            // A message too old for the bot to edit: Telegram sends only its chat and ID, with date 0.
            'message' => ['chat' => self::privateChat($user), 'message_id' => self::annasMessageId($booking), 'date' => 0],
            'chat_instance' => (string) $user['id'],
            'data' => self::annasTimeData($booking),
        ]);
    }

    /**
     * Anna's next booking made in the bot.
     */
    public static function annasBooking(): ?Booking
    {
        return Booking::query()
            ->with('specialist')
            ->whereHas('client', fn ($query) => $query->where('telegram_id', Personas::ALL['anna']['id']))
            ->where('status', BookingStatus::Confirmed)
            ->where('starts_at', '>', CarbonImmutable::now())
            ->whereNotNull('request_key')
            ->orderBy('starts_at')
            ->first();
    }

    /**
     * The time button for her booking, with her specialist.
     */
    public static function annasTimeData(Booking $booking): string
    {
        return "t:{$booking->service_id}:{$booking->specialist_id}:{$booking->starts_at->getTimestamp()}";
    }

    /**
     * The ID of the message she booked in: "tg:{chat}:{message}".
     */
    private static function annasMessageId(Booking $booking): int
    {
        $parts = explode(':', (string) $booking->request_key);

        return (int) end($parts);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function deliver(int $userId, string $type, array $body): void
    {
        // The row's auto-increment ID becomes the update_id, the message_id and the callback query ID.
        $row = SimulatedUpdate::query()->create(['user_id' => $userId, 'type' => $type, 'payload' => []]);

        $body = match ($type) {
            'message' => ['message_id' => $row->id] + $body,
            'callback_query' => ['id' => self::callbackId($row->id)] + $body,
            default => $body,
        };

        $update = ['update_id' => $row->id, $type => $body];
        $row->update(['payload' => $update]);

        $response = Http::timeout(10)
            ->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => WebhookSecret::value()])
            ->post((string) config('telegram.simulator_webhook_url'), $update);

        if (! $response->successful()) {
            throw new RuntimeException("The webhook answered HTTP {$response->status()}.");
        }
    }

    public static function callbackId(int $updateId): string
    {
        return 'sim-'.$updateId;
    }

    /**
     * @param  array{id: int, first_name: string, username: string}  $user
     * @return array<string, mixed>
     */
    private static function from(array $user): array
    {
        return ['id' => $user['id'], 'is_bot' => false, 'first_name' => $user['first_name'], 'username' => $user['username'], 'language_code' => 'en'];
    }

    /**
     * @param  array{id: int, first_name: string, username: string}  $user
     * @return array<string, mixed>
     */
    private static function privateChat(array $user): array
    {
        return ['id' => $user['id'], 'type' => 'private', 'first_name' => $user['first_name'], 'username' => $user['username']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function bot(): array
    {
        return ['id' => FakeBotApi::BOT_ID, 'is_bot' => true, 'first_name' => 'Sample Studio Bot', 'username' => (string) config('telegram.bot_username')];
    }
}
