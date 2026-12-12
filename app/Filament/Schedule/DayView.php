<?php

namespace App\Filament\Schedule;

use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Filament\Resources\Bookings\BookingResource;
use App\Models\Booking;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\TimeOff;
use App\Models\WorkingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One day of the studio's schedule, laid out for the Schedule page: a column per specialist, in local
 * minutes from midnight. Free times come from the same hours, days off and bookings as the bot uses;
 * saving a booking checks them again anyway (B14).
 */
final class DayView
{
    // Pixels per minute: a 30-minute visit is 48 px, two readable lines.
    public const MINUTE_PX = 1.6;

    // How far ahead the page looks for the next working day.
    private const LOOK_AHEAD_DAYS = 14;

    public function __construct(private readonly Availability $availability) {}

    /**
     * Today, or, if nobody works today or working hours are over, the next day someone does, with a note saying so.
     *
     * @return array{CarbonImmutable, ?string}
     */
    public function defaultDay(): array
    {
        $today = $this->availability->today();

        if ($this->someoneWorks($today, CarbonImmutable::now())) {
            return [$today, null];
        }

        $note = ($this->someoneWorks($today) ? 'Working hours are over for today, ' : 'The studio is closed today, ')
            .$today->format('l, M j').'. Showing the next working day.';

        for ($offset = 1; $offset <= self::LOOK_AHEAD_DAYS; $offset++) {
            $day = $today->addDays($offset);

            if ($this->someoneWorks($day)) {
                return [$day, $note];
            }
        }

        return [$today, null];
    }

    /**
     * Whether someone works on the day; with $after, whether someone still works after that moment.
     */
    public function someoneWorks(CarbonImmutable $day, ?CarbonImmutable $after = null): bool
    {
        [$from, $until] = $this->bounds($day);
        $timeOffs = $this->timeOffs($from, $until);
        $afterMinute = $after !== null ? $this->minutes($after, $from) : -1;

        foreach (Specialist::query()->where('is_active', true)->with('workingHours')->get() as $specialist) {
            foreach ($this->working($specialist, $day, $from, $timeOffs) as [, $end]) {
                if ($end > $afterMinute) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(CarbonImmutable $day): array
    {
        [$from, $until] = $this->bounds($day);
        $now = CarbonImmutable::now();
        $timeOffs = $this->timeOffs($from, $until);

        $bookings = Booking::query()
            ->occupying()
            ->where('starts_at', '<', $until)
            ->where('blocked_until', '>', $from)
            ->with('client')
            ->orderBy('starts_at')
            ->get();

        $specialists = Specialist::query()
            ->with('workingHours')
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $bookings->pluck('specialist_id')))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $columns = [];
        $start = 9 * 60;
        $end = 18 * 60;
        $first = true;

        foreach ($specialists as $specialist) {
            $hours = $this->stretches($specialist, $day);
            $own = $bookings->where('specialist_id', $specialist->id);

            foreach ([...$hours, ...$own->map(fn (Booking $booking) => [$this->minutes($booking->starts_at, $from), $this->minutes($booking->blocked_until, $from)])->all()] as [$a, $b]) {
                $start = $first ? $a : min($start, $a);
                $end = $first ? $b : max($end, $b);
                $first = false;
            }

            $columns[] = ['specialist' => $specialist, 'hours' => $hours, 'bookings' => $own];
        }

        // Whole hours around everything there is to show.
        $start = intdiv($start, 60) * 60;
        $end = min(24 * 60, (int) ceil($end / 60) * 60);

        return [
            'day' => $day,
            'isToday' => $day->equalTo($this->availability->today()),
            'nobodyWorks' => ! $this->someoneWorks($day),
            'start' => $start,
            'end' => $end,
            'height' => self::px($end - $start),
            'hours' => array_map(fn (int $minute) => ['label' => sprintf('%02d:00', intdiv($minute, 60)), 'top' => self::px($minute - $start)], range($start, $end - 1, 60)),
            'nowTop' => $day->equalTo($this->availability->today()) ? $this->nowTop($now, $from, $start, $end) : null,
            'columns' => array_map(fn (array $column) => $this->column($column['specialist'], $column['hours'], $column['bookings'], $day, $from, $timeOffs, $start, $end, $now), $columns),
        ];
    }

    /**
     * @param  list<array{int, int}>  $hours
     * @param  Collection<int, Booking>  $bookings
     * @param  Collection<int, TimeOff>  $timeOffs
     * @return array<string, mixed>
     */
    private function column(Specialist $specialist, array $hours, Collection $bookings, CarbonImmutable $day, CarbonImmutable $from, Collection $timeOffs, int $start, int $end, CarbonImmutable $now): array
    {
        $shades = [];
        $cursor = $start;

        // Not working: before, between (a break) and after the working stretches.
        foreach ($hours as [$a, $b]) {
            if ($a > $cursor) {
                $shades[] = $cursor === $start
                    ? $this->shade($cursor, $a, 'Not working', 'off', $start)
                    : $this->shade($cursor, $a, 'Break', 'break', $start);
            }

            $cursor = max($cursor, $b);
        }

        if ($cursor < $end) {
            $shades[] = $this->shade($cursor, $end, $hours === [] ? 'Day off' : 'Not working', 'off', $start);
        }

        $off = [];

        foreach ($timeOffs->filter(fn (TimeOff $timeOff) => $timeOff->specialist_id === null || $timeOff->specialist_id === $specialist->id) as $timeOff) {
            $a = max($start, $this->minutes($timeOff->starts_at, $from));
            $b = min($end, $this->minutes($timeOff->ends_at, $from));
            $off[] = [$a, $b];

            if ($b > $a) {
                $label = ($timeOff->specialist_id === null ? 'Studio closed' : 'Time off').($timeOff->reason !== null && $timeOff->reason !== '' ? ': '.$timeOff->reason : '');
                $shades[] = $this->shade($a, $b, $label, 'time-off', $start);
            }
        }

        $taken = $bookings->map(fn (Booking $booking) => [$this->minutes($booking->starts_at, $from), $this->minutes($booking->blocked_until, $from)])->all();
        $free = [];

        if ($specialist->is_active) {
            $step = StudioSettings::ADMIN_SLOT_STEP_MINUTES;

            foreach ($hours as [$a, $b]) {
                for ($minute = $a; $minute + $step <= $b; $minute += $step) {
                    $cell = [$minute, $minute + $step];

                    $startsAt = $this->startsAt($day, $minute);

                    // Taken, off, already past, or a time the clocks skip.
                    if (self::overlapsAny($cell, $taken) || self::overlapsAny($cell, $off) || $startsAt === null || $startsAt <= $now) {
                        continue;
                    }

                    $time = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
                    $free[] = [
                        'top' => self::px($minute - $start),
                        'height' => self::px($step),
                        'time' => $time,
                        'url' => BookingResource::getUrl('create', ['specialist' => $specialist->id, 'date' => $day->format('Y-m-d'), 'time' => $time]),
                    ];
                }
            }
        }

        return [
            'id' => $specialist->id,
            'name' => $specialist->name,
            'inactive' => ! $specialist->is_active,
            'shades' => $shades,
            'free' => $free,
            'bookings' => $bookings->map(fn (Booking $booking) => $this->block($booking, $from, $start, $now))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function block(Booking $booking, CarbonImmutable $from, int $start, CarbonImmutable $now): array
    {
        $a = max($start, $this->minutes($booking->starts_at, $from));
        $b = $this->minutes($booking->ends_at, $from);
        $buffer = $this->minutes($booking->blocked_until, $from) - $b;

        [$mark, $label] = match (true) {
            $booking->status === BookingStatus::Completed => ['✓', 'Completed'],
            $booking->status === BookingStatus::NoShow => ['✕', 'No-show'],
            $booking->attention !== null => ['⚠', 'Needs attention'],
            $booking->starts_at <= $now => ['', 'Not marked yet'],
            default => ['', 'Confirmed'],
        };

        return [
            'id' => $booking->id,
            'top' => self::px($a - $start),
            'height' => self::px(max(15, $b - $a)),
            'bufferHeight' => self::px(max(0, $buffer)),
            'time' => sprintf('%s–%s', $this->clock($booking->starts_at), $this->clock($booking->ends_at)),
            'service' => $booking->service_name,
            'client' => $booking->client->name,
            'status' => $booking->status->value,
            'attention' => $booking->attention !== null,
            'past' => $booking->starts_at <= $now,
            'mark' => $mark,
            'label' => $label,
            'byStudio' => $booking->source === BookingSource::Admin,
            'url' => BookingResource::getUrl('view', ['record' => $booking]),
        ];
    }

    /**
     * Working stretches of the day in local minutes, from the weekly hours.
     *
     * @return list<array{int, int}>
     */
    private function stretches(Specialist $specialist, CarbonImmutable $day): array
    {
        return array_values($specialist->workingHours
            ->where('weekday', $day->dayOfWeekIso)
            ->sortBy('starts_at')
            ->map(fn (WorkingHours $hours) => [self::clockMinutes($hours->starts_at), self::clockMinutes($hours->ends_at)])
            ->all());
    }

    /**
     * The parts of the working stretches not covered by time off.
     *
     * @param  Collection<int, TimeOff>  $timeOffs
     * @return list<array{int, int}>
     */
    private function working(Specialist $specialist, CarbonImmutable $day, CarbonImmutable $from, Collection $timeOffs): array
    {
        $open = $this->stretches($specialist, $day);

        foreach ($timeOffs->filter(fn (TimeOff $timeOff) => $timeOff->specialist_id === null || $timeOff->specialist_id === $specialist->id) as $timeOff) {
            [$a, $b] = [$this->minutes($timeOff->starts_at, $from), $this->minutes($timeOff->ends_at, $from)];
            $left = [];

            foreach ($open as [$x, $y]) {
                if ($b <= $x || $a >= $y) {
                    $left[] = [$x, $y];

                    continue;
                }

                if ($a > $x) {
                    $left[] = [$x, $a];
                }

                if ($b < $y) {
                    $left[] = [$b, $y];
                }
            }

            $open = $left;
        }

        return $open;
    }

    /**
     * @return Collection<int, TimeOff>
     */
    private function timeOffs(CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return TimeOff::query()->where('starts_at', '<', $until)->where('ends_at', '>', $from)->get();
    }

    /**
     * The UTC instants of the local day's start and the next day's start.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function bounds(CarbonImmutable $day): array
    {
        return [$this->availability->instant($day, 0, 0), $this->availability->instant($day->addDay(), 0, 0)];
    }

    /**
     * An instant as wall-clock minutes of the local day: 0 before it starts, 1440 after it ends.
     */
    private function minutes(CarbonImmutable $instant, CarbonImmutable $dayStart): int
    {
        $timezone = StudioSettings::current()->timezone;
        $local = $instant->setTimezone($timezone);
        $day = $dayStart->setTimezone($timezone)->format('Y-m-d');

        return match ($local->format('Y-m-d') <=> $day) {
            -1 => 0,
            1 => 24 * 60,
            default => $local->hour * 60 + $local->minute,
        };
    }

    private function startsAt(CarbonImmutable $day, int $minute): ?CarbonImmutable
    {
        try {
            return $this->availability->instant($day, intdiv($minute, 60), $minute % 60);
        } catch (BookingRefused) {
            return null;
        }
    }

    private function clock(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(StudioSettings::current()->timezone)->format('H:i');
    }

    private function nowTop(CarbonImmutable $now, CarbonImmutable $from, int $start, int $end): ?float
    {
        $minute = $this->minutes($now, $from);

        return $minute >= $start && $minute <= $end ? self::px($minute - $start) : null;
    }

    /**
     * @return array{top: float, height: float, label: string, kind: string}
     */
    private function shade(int $a, int $b, string $label, string $kind, int $start): array
    {
        return ['top' => self::px($a - $start), 'height' => self::px($b - $a), 'label' => $label, 'kind' => $kind];
    }

    /**
     * @param  array{int, int}  $cell
     * @param  array<int, array{int, int}>  $intervals
     */
    private static function overlapsAny(array $cell, array $intervals): bool
    {
        foreach ($intervals as [$a, $b]) {
            if ($cell[0] < $b && $cell[1] > $a) {
                return true;
            }
        }

        return false;
    }

    private static function clockMinutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time);

        return (int) $hour * 60 + (int) $minute;
    }

    private static function px(int $minutes): float
    {
        return round($minutes * self::MINUTE_PX, 1);
    }
}
