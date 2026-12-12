<?php

namespace App\Booking;

use App\Enums\BookingSource;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\WorkingHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The one place that decides which times can be booked. The bot and the admin panel both ask it;
 * it knows nothing about either.
 *
 * Working hours are in the studio's local time, everything else in UTC. Candidate times are walked
 * on the local clock, so a time that does not exist when the clocks go forward is never offered,
 * and a time that happens twice when they go back is offered once (B06).
 */
final class Availability
{
    /**
     * How far ahead the admin panel looks for free time.
     */
    public const ADMIN_DAYS_AHEAD = 90;

    /**
     * Read once per public call: the rules may change between calls, not during one.
     */
    private ?StudioSettings $settings = null;

    /**
     * Today in the studio's time zone, at local midnight.
     */
    public function today(): CarbonImmutable
    {
        $this->settings = StudioSettings::current();

        return $this->todayLocal();
    }

    /**
     * The given date as a local day of the studio, at local midnight.
     */
    public function localDay(CarbonImmutable $date): CarbonImmutable
    {
        $this->settings = StudioSettings::current();

        return $this->dayOf($date);
    }

    /**
     * The UTC instant of a wall-clock time on a local day, as the slots read it. Of a time that happens
     * twice when the clocks go back, the first one.
     *
     * @throws BookingRefused for a time the clocks skip when they go forward (B06)
     */
    public function instant(CarbonImmutable $date, int $hour, int $minute): CarbonImmutable
    {
        $this->settings = StudioSettings::current();
        $wallClock = $this->wallClock($this->dayOf($date), $hour, $minute);

        if ($wallClock->hour !== $hour || $wallClock->minute !== $minute) {
            throw new BookingRefused(Refusal::NoSuchTime);
        }

        return $wallClock->utc();
    }

    /**
     * Free start times on a local day. Without a specialist: times when any specialist who does the service is free.
     *
     * @return list<Slot>
     */
    public function slots(Appointment $appointment, ?Specialist $specialist, CarbonImmutable $day, BookingSource $source): array
    {
        $this->settings = StudioSettings::current();
        $day = $this->dayOf($day);
        $specialists = $this->specialists($appointment, $specialist);
        $calendar = $this->calendar($specialists, $day, $day->addDay(), $appointment);

        return $this->slotsOn($calendar, $specialists, $appointment, $day, $source);
    }

    /**
     * Local days from $from on that have at least one free time, up to $limit of them.
     *
     * @return list<CarbonImmutable>
     */
    public function days(Appointment $appointment, ?Specialist $specialist, CarbonImmutable $from, int $limit, BookingSource $source): array
    {
        $this->settings = StudioSettings::current();
        $first = $this->dayOf($from)->max($this->todayLocal());
        $last = $this->lastDay($source);
        $specialists = $this->specialists($appointment, $specialist);
        $calendar = $this->calendar($specialists, $first, $last->addDay(), $appointment);
        $days = [];

        for ($day = $first; $day <= $last && count($days) < $limit; $day = $day->addDay()) {
            if ($this->slotsOn($calendar, $specialists, $appointment, $day, $source) !== []) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /**
     * The first free time at or after $after: what to offer when the chosen time was just taken (B01).
     */
    public function nearest(Appointment $appointment, ?Specialist $specialist, CarbonImmutable $after, BookingSource $source): ?Slot
    {
        $this->settings = StudioSettings::current();
        $first = $this->dayOf($after->setTimezone($this->settings()->timezone))->max($this->todayLocal());
        $last = $this->lastDay($source);
        $specialists = $this->specialists($appointment, $specialist);
        $calendar = $this->calendar($specialists, $first, $last->addDay(), $appointment);

        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            foreach ($this->slotsOn($calendar, $specialists, $appointment, $day, $source) as $slot) {
                if ($slot->startsAt >= $after) {
                    return $slot;
                }
            }
        }

        return null;
    }

    /**
     * Why the specialist cannot take the appointment at this time, or null if they can.
     * Call it under the specialist's lock before saving (see Bookings).
     */
    public function check(Specialist $specialist, Appointment $appointment, CarbonImmutable $startsAt, BookingSource $source): ?Refusal
    {
        $this->settings = StudioSettings::current();
        $specialists = $this->specialists($appointment, $specialist);

        if ($specialists->isEmpty()) {
            return Refusal::SpecialistUnavailable;
        }

        $startsAt = $startsAt->utc();
        $calendar = Calendar::load([$specialist->id], $startsAt, $startsAt->addMinutes($appointment->occupiedMinutes()), $appointment->movingBookingId);

        return $this->refusal($calendar, $specialists->firstOrFail(), $appointment, $startsAt, $source);
    }

    /**
     * Like check(), for a specialist or, without one, for anyone who does the service: null if someone is free.
     * Of several reasons, a taken time is the one worth telling.
     */
    public function checkAnyone(Appointment $appointment, ?Specialist $specialist, CarbonImmutable $startsAt, BookingSource $source): ?Refusal
    {
        if ($specialist !== null) {
            return $this->check($specialist, $appointment, $startsAt, $source);
        }

        $refusals = [];

        foreach (Specialist::offering($appointment->service)->get() as $candidate) {
            $refusal = $this->check($candidate, $appointment, $startsAt, $source);

            if ($refusal === null) {
                return null;
            }

            $refusals[] = $refusal;
        }

        return in_array(Refusal::Taken, $refusals, true) ? Refusal::Taken : ($refusals[0] ?? Refusal::SpecialistUnavailable);
    }

    /**
     * @param  Collection<int, Specialist>  $specialists
     * @return list<Slot>
     */
    private function slotsOn(Calendar $calendar, Collection $specialists, Appointment $appointment, CarbonImmutable $day, BookingSource $source): array
    {
        $step = $this->step($source);
        /** @var array<int, array<int, int>> $free Timestamp => specialist IDs */
        $free = [];

        foreach ($specialists as $specialist) {
            foreach ($this->hoursOn($specialist, $day) as $hours) {
                $from = self::minutes($hours->starts_at);
                $until = self::minutes($hours->ends_at);

                for ($minute = (int) ceil($from / $step) * $step; $minute < $until; $minute += $step) {
                    $wallClock = $this->wallClock($day, intdiv($minute, 60), $minute % 60);

                    // The clocks jumped over this time (B06).
                    if ($wallClock->hour * 60 + $wallClock->minute !== $minute || ! $wallClock->isSameDay($day)) {
                        continue;
                    }

                    $startsAt = $wallClock->utc();

                    if ($this->refusal($calendar, $specialist, $appointment, $startsAt, $source) === null) {
                        $free[$startsAt->getTimestamp()][$specialist->id] = $specialist->id;
                    }
                }
            }
        }

        ksort($free);
        $slots = [];

        foreach ($free as $timestamp => $ids) {
            $slots[] = new Slot(CarbonImmutable::createFromTimestamp($timestamp, 'UTC'), array_values($ids));
        }

        return $slots;
    }

    private function refusal(Calendar $calendar, Specialist $specialist, Appointment $appointment, CarbonImmutable $startsAt, BookingSource $source): ?Refusal
    {
        $settings = $this->settings();
        $now = CarbonImmutable::now();
        $local = $startsAt->setTimezone($settings->timezone);

        if ($source === BookingSource::Bot) {
            if ($startsAt < $now->addMinutes($settings->min_notice_minutes)) {
                return $startsAt <= $now ? Refusal::InPast : Refusal::TooSoon;
            }

            if ($local->startOfDay() > $this->todayLocal()->addDays($settings->max_days_ahead)) {
                return Refusal::TooFar;
            }
        } elseif ($startsAt <= $now) {
            return Refusal::InPast;
        }

        // On the grid, and the same instant the slots use for this wall-clock time: of a time that
        // happens twice when the clocks go back, only the first one (B06).
        if ($local->second !== 0
            || ($local->hour * 60 + $local->minute) % $this->step($source) !== 0
            || ! $this->wallClock($local->startOfDay(), $local->hour, $local->minute)->equalTo($startsAt)) {
            return Refusal::OffGrid;
        }

        $until = $startsAt->addMinutes($appointment->occupiedMinutes());
        $day = $local->startOfDay();
        $fits = false;

        // The service and the buffer after it fit in one stretch of working time:
        // not across a break and not past the end of the day (B05).
        foreach ($this->hoursOn($specialist, $day) as $hours) {
            if ($day->setTimeFromTimeString($hours->starts_at) <= $startsAt && $until <= $day->setTimeFromTimeString($hours->ends_at)) {
                $fits = true;
                break;
            }
        }

        if (! $fits) {
            return Refusal::OutsideHours;
        }

        if ($calendar->isOff($specialist->id, $startsAt, $until)) {
            return Refusal::Closed;
        }

        if ($calendar->isBooked($specialist->id, $startsAt, $until)) {
            return Refusal::Taken;
        }

        return null;
    }

    /**
     * Active specialists who do the service, with their working hours. For a moved booking: only its own specialist.
     *
     * @return Collection<int, Specialist>
     */
    private function specialists(Appointment $appointment, ?Specialist $specialist): Collection
    {
        return Specialist::offering($appointment->service)
            ->when($specialist !== null, fn ($query) => $query->whereKey($specialist?->id))
            ->with('workingHours')
            ->get();
    }

    /**
     * @param  Collection<int, Specialist>  $specialists
     */
    private function calendar(Collection $specialists, CarbonImmutable $firstDay, CarbonImmutable $endDay, Appointment $appointment): Calendar
    {
        return Calendar::load(
            $specialists->modelKeys(),
            $firstDay->utc(),
            // An appointment starting late in the day may run past local midnight.
            $endDay->utc()->addMinutes($appointment->occupiedMinutes()),
            $appointment->movingBookingId,
        );
    }

    /**
     * @return iterable<WorkingHours>
     */
    private function hoursOn(Specialist $specialist, CarbonImmutable $day): iterable
    {
        return $specialist->workingHours->where('weekday', $day->isoWeekday());
    }

    private function todayLocal(): CarbonImmutable
    {
        return CarbonImmutable::now($this->settings()->timezone)->startOfDay();
    }

    /**
     * The calendar date of $date, as written, at the studio's local midnight.
     */
    private function dayOf(CarbonImmutable $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->format('Y-m-d'), $this->settings()->timezone);
    }

    private function wallClock(CarbonImmutable $localDay, int $hour, int $minute): CarbonImmutable
    {
        return $localDay->setTime($hour, $minute);
    }

    private function lastDay(BookingSource $source): CarbonImmutable
    {
        return $this->todayLocal()->addDays($source === BookingSource::Bot ? $this->settings()->max_days_ahead : self::ADMIN_DAYS_AHEAD);
    }

    private function step(BookingSource $source): int
    {
        return $source === BookingSource::Bot ? $this->settings()->bot_slot_step_minutes : StudioSettings::ADMIN_SLOT_STEP_MINUTES;
    }

    private function settings(): StudioSettings
    {
        return $this->settings ??= StudioSettings::current();
    }

    /**
     * "09:30:00" => 570
     */
    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
