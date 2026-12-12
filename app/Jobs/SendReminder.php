<?php

namespace App\Jobs;

use App\Booking\Reminders;
use App\Bot\Keyboard;
use App\Bot\Texts;
use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\BookingReminder;
use App\Models\EventLog;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SendReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    public function __construct(
        public readonly int $reminderId,
        // The simulator's "Send reminders now": send even though it is not the time yet.
        public readonly bool $ignoreSchedule = false,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(BotApi $bot, Reminders $reminders): void
    {
        $reminder = BookingReminder::query()->with('booking.client', 'booking.specialist')->find($this->reminderId);

        if ($reminder === null || $reminder->status !== ReminderStatus::Queued) {
            return;
        }

        // The booking may have been cancelled or moved since the reminder was queued (B08).
        if (! $reminders->stillWanted($reminder, $this->ignoreSchedule)) {
            $reminder->update(['status' => ReminderStatus::Skipped]);

            return;
        }

        $booking = $reminder->booking;
        $chatId = $booking->client->telegram_id;

        if ($chatId === null) {
            $reminder->update(['status' => ReminderStatus::Skipped]);

            return;
        }

        // The first reminder lets the client confirm or cancel.
        $keyboard = $reminder->kind === ReminderKind::DayBefore
            ? Keyboard::make()->row(["I'll be there" => "ok:{$booking->id}", 'Cancel' => "x:{$booking->id}"])
            : Keyboard::make();

        try {
            $bot->sendMessage($chatId, Texts::reminder($booking, $reminder->kind), $keyboard->toMarkup());
        } catch (TelegramForbiddenException) {
            // The client blocked the bot: the admin has to tell them (B12).
            $reminder->update(['status' => ReminderStatus::Undeliverable]);
            SendTelegramMessage::undeliverable($chatId, $booking->id, 'The client blocked the bot: the reminder was not delivered.');

            return;
        } catch (TelegramRateLimitedException|TelegramUnavailableException $e) {
            throw $e;
        } catch (TelegramException $e) {
            $this->fail($e);

            return;
        }

        $reminder->update(['status' => ReminderStatus::Sent, 'sent_at' => CarbonImmutable::now()]);
        EventLog::record(EventType::ReminderSent, Actor::System, $booking, data: ['kind' => $reminder->kind->value]);
    }

    public function failed(?Throwable $exception): void
    {
        $reminder = BookingReminder::query()->with('booking.client')->find($this->reminderId);

        if ($reminder === null || $reminder->booking->client->telegram_id === null) {
            return;
        }

        $reminder->update(['status' => ReminderStatus::Failed]);
        SendTelegramMessage::undeliverable($reminder->booking->client->telegram_id, $reminder->booking_id, 'Telegram did not deliver the reminder.');
    }
}
