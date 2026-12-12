<?php

namespace App\Jobs;

use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\EventType;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends a message from the queue, so a slow or failing Telegram never holds up or undoes a booking (B16).
 * The text is HTML: escape anything a user wrote.
 *
 * With a booking: if the client cannot be reached, the booking is marked for the admin (B12).
 */
final class SendTelegramMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function __construct(
        public readonly int $chatId,
        public readonly string $html,
        public readonly ?array $replyMarkup = null,
        public readonly ?int $bookingId = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(BotApi $bot): void
    {
        try {
            $bot->sendMessage($this->chatId, $this->html, $this->replyMarkup);
        } catch (TelegramForbiddenException) {
            // The client blocked the bot: retrying will not help.
            self::undeliverable($this->chatId, $this->bookingId, 'The client blocked the bot.');
        } catch (TelegramRateLimitedException|TelegramUnavailableException $e) {
            throw $e;
        } catch (TelegramException $e) {
            // Any other error (bad request) will not go away by itself.
            $this->fail($e);
        }
    }

    public function failed(?Throwable $exception): void
    {
        self::undeliverable($this->chatId, $this->bookingId, 'Telegram did not accept the message.');
    }

    /**
     * Marks the client unreachable and, for a booking, asks the admin to tell them.
     */
    public static function undeliverable(int $chatId, ?int $bookingId, string $reason): void
    {
        $client = Client::query()->where('telegram_id', $chatId)->first();

        if ($client === null) {
            return;
        }

        $client->update(['can_message' => false]);
        $booking = $bookingId === null ? null : Booking::query()->find($bookingId);
        $booking?->update(['attention' => Attention::Undeliverable]);

        EventLog::record(EventType::MessageUndeliverable, Actor::System, $booking, $client, ['reason' => $reason]);
    }
}
