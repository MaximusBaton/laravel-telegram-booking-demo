<?php

namespace App\Booking;

use App\Models\Booking;
use App\Models\TimeOff;
use Carbon\CarbonImmutable;

/**
 * Bookings and time off of some specialists over a stretch of time, loaded once.
 */
final class Calendar
{
    /**
     * @param  array<int, list<array{CarbonImmutable, CarbonImmutable}>>  $busy  Per specialist: from, until
     * @param  list<array{int|null, CarbonImmutable, CarbonImmutable}>  $off  Specialist (null: the studio), from, until
     */
    private function __construct(
        private readonly array $busy,
        private readonly array $off,
    ) {}

    /**
     * @param  array<int, int|string>  $specialistIds
     */
    public static function load(array $specialistIds, CarbonImmutable $from, CarbonImmutable $until, ?int $ignoreBookingId = null): self
    {
        $busy = [];

        $bookings = Booking::query()
            ->occupying()
            ->whereIn('specialist_id', $specialistIds)
            ->where('starts_at', '<', $until->utc())
            ->where('blocked_until', '>', $from->utc())
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->get(['id', 'specialist_id', 'starts_at', 'blocked_until']);

        foreach ($bookings as $booking) {
            $busy[$booking->specialist_id][] = [$booking->starts_at, $booking->blocked_until];
        }

        $off = array_values(TimeOff::query()
            ->where(fn ($query) => $query->whereIn('specialist_id', $specialistIds)->orWhereNull('specialist_id'))
            ->where('starts_at', '<', $until->utc())
            ->where('ends_at', '>', $from->utc())
            ->get(['specialist_id', 'starts_at', 'ends_at'])
            ->map(fn (TimeOff $timeOff) => [$timeOff->specialist_id, $timeOff->starts_at, $timeOff->ends_at])
            ->all());

        return new self($busy, $off);
    }

    public function isOff(int $specialistId, CarbonImmutable $from, CarbonImmutable $until): bool
    {
        foreach ($this->off as [$owner, $offFrom, $offUntil]) {
            if (($owner === null || $owner === $specialistId) && $offFrom < $until && $from < $offUntil) {
                return true;
            }
        }

        return false;
    }

    public function isBooked(int $specialistId, CarbonImmutable $from, CarbonImmutable $until): bool
    {
        foreach ($this->busy[$specialistId] ?? [] as [$busyFrom, $busyUntil]) {
            if ($busyFrom < $until && $from < $busyUntil) {
                return true;
            }
        }

        return false;
    }
}
