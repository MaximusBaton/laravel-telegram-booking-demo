<?php

namespace App\Booking;

use App\Enums\BookingStatus;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\SendReminder;
use App\Models\Booking;
use App\Models\BookingReminder;
use Carbon\CarbonImmutable;

/**
 * Reminders a day and two hours before a visit. Each one is planned for the booking's time when it
 * was made: if the booking moves or is cancelled, it is not sent (B08).
 */
final class Reminders
{
    /**
     * Plans the reminders for the booking's current time. One whose moment has already passed is not
     * planned at all: a booking made 5 hours ahead gets no day-before reminder (B09).
     */
    public function plan(Booking $booking): void
    {
        $this->dropOutdated($booking);

        if ($booking->status !== BookingStatus::Confirmed || $booking->client->telegram_id === null) {
            return;
        }

        $now = CarbonImmutable::now();

        foreach (ReminderKind::cases() as $kind) {
            $dueAt = $booking->starts_at->subMinutes($kind->minutesBefore());

            if ($dueAt <= $now) {
                continue;
            }

            $reminder = BookingReminder::query()->firstOrCreate(
                ['booking_id' => $booking->id, 'kind' => $kind, 'for_starts_at' => $booking->starts_at],
                ['due_at' => $dueAt, 'status' => ReminderStatus::Pending],
            );

            // Moved away and back again: the reminder dropped on the way is wanted again. One already sent is not sent twice.
            if ($reminder->status === ReminderStatus::Skipped) {
                $reminder->update(['due_at' => $dueAt, 'status' => ReminderStatus::Pending]);
            }
        }
    }

    /**
     * Reminders not sent yet that no longer fit the booking: it was cancelled or moved.
     */
    public function dropOutdated(Booking $booking): void
    {
        BookingReminder::query()
            ->where('booking_id', $booking->id)
            ->whereIn('status', [ReminderStatus::Pending, ReminderStatus::Queued])
            ->when(
                $booking->status === BookingStatus::Confirmed,
                fn ($query) => $query->where('for_starts_at', '!=', $booking->starts_at),
            )
            ->update(['status' => ReminderStatus::Skipped]);
    }

    /**
     * Queues the reminders that are due. Run every minute by the scheduler.
     */
    public function dispatchDue(): int
    {
        $count = 0;

        BookingReminder::query()
            ->where('status', ReminderStatus::Pending)
            ->where('due_at', '<=', CarbonImmutable::now())
            ->with('booking')
            ->orderBy('due_at')
            ->each(function (BookingReminder $reminder) use (&$count) {
                if (! $this->stillWanted($reminder)) {
                    $reminder->update(['status' => ReminderStatus::Skipped]);

                    return;
                }

                // Only one run of the scheduler takes it.
                $taken = BookingReminder::query()
                    ->whereKey($reminder->id)
                    ->where('status', ReminderStatus::Pending)
                    ->update(['status' => ReminderStatus::Queued]);

                if ($taken === 1) {
                    SendReminder::dispatch($reminder->id);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Sends the day-before reminder right away: for the simulator, instead of waiting a day.
     */
    public function sendNow(Booking $booking): BookingReminder
    {
        $reminder = BookingReminder::query()->updateOrCreate(
            ['booking_id' => $booking->id, 'kind' => ReminderKind::DayBefore, 'for_starts_at' => $booking->starts_at],
            ['due_at' => CarbonImmutable::now(), 'status' => ReminderStatus::Queued, 'sent_at' => null],
        );

        SendReminder::dispatch($reminder->id, ignoreSchedule: true);

        return $reminder;
    }

    /**
     * Still for the booking as it is now, and not too late.
     */
    public function stillWanted(BookingReminder $reminder, bool $ignoreSchedule = false): bool
    {
        $booking = $reminder->booking;
        $now = CarbonImmutable::now();

        if ($booking->status !== BookingStatus::Confirmed || ! $booking->starts_at->equalTo($reminder->for_starts_at) || $booking->starts_at <= $now) {
            return false;
        }

        return $ignoreSchedule || $now < $booking->starts_at->subMinutes($reminder->kind->lastMinutesBefore());
    }
}
