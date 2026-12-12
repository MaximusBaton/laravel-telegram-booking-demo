<?php

namespace Tests\Support;

use App\Booking\Slot;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\TimeOff;
use Carbon\CarbonImmutable;

/**
 * A studio in Berlin with the demo rules, and helpers that take local Berlin times.
 *
 * "Now" is frozen at Monday 11 January 2027, 08:00 in Berlin (07:00 UTC), unless a test moves it.
 */
trait Studio
{
    /**
     * Monday to Friday, 9 to 6 with a lunch break from 1 to 2.
     */
    protected const WEEKDAYS = [
        1 => [['09:00', '13:00'], ['14:00', '18:00']],
        2 => [['09:00', '13:00'], ['14:00', '18:00']],
        3 => [['09:00', '13:00'], ['14:00', '18:00']],
        4 => [['09:00', '13:00'], ['14:00', '18:00']],
        5 => [['09:00', '13:00'], ['14:00', '18:00']],
    ];

    protected function setUpStudio(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-11 08:00', 'Europe/Berlin'));
        StudioSettings::query()->create();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function setRules(array $values): void
    {
        StudioSettings::current()->update($values);
    }

    /**
     * A local Berlin time ("2027-01-12 10:00") as a UTC instant. Of a time that happens twice when the
     * clocks go back, the first one, as the app reads it.
     */
    protected function local(string $dateTime): CarbonImmutable
    {
        [$date, $time] = explode(' ', $dateTime);
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return CarbonImmutable::parse($date, 'Europe/Berlin')->setTime($hour, $minute)->utc();
    }

    protected function service(string $name = 'Haircut', int $duration = 60, int $buffer = 0): Service
    {
        return Service::factory()->create(['name' => $name, 'duration_minutes' => $duration, 'buffer_minutes' => $buffer]);
    }

    /**
     * @param  array<int, list<array{string, string}>>  $hours  ISO weekday => [from, until] in local time
     * @param  list<Service>  $services
     */
    protected function specialist(string $name, array $services, array $hours = self::WEEKDAYS, int $sortOrder = 0): Specialist
    {
        $specialist = Specialist::factory()->create(['name' => $name, 'sort_order' => $sortOrder]);
        $specialist->services()->attach(array_map(fn (Service $service) => $service->id, $services));

        foreach ($hours as $weekday => $stretches) {
            foreach ($stretches as [$from, $until]) {
                $specialist->workingHours()->create(['weekday' => $weekday, 'starts_at' => $from, 'ends_at' => $until]);
            }
        }

        return $specialist;
    }

    protected function client(string $name = 'Anna', ?int $telegramId = null): Client
    {
        return Client::factory()->create(['name' => $name, 'telegram_id' => $telegramId ?? Client::factory()->make()->telegram_id]);
    }

    /**
     * A booking written straight to the database, as if made earlier.
     */
    protected function existingBooking(Specialist $specialist, Service $service, string $localStart, ?Client $client = null, BookingStatus $status = BookingStatus::Confirmed): Booking
    {
        $startsAt = $this->local($localStart);
        $endsAt = $startsAt->addMinutes($service->duration_minutes);

        return Booking::query()->create([
            'client_id' => ($client ?? $this->client('Maria'))->id,
            'specialist_id' => $specialist->id,
            'service_id' => $service->id,
            'service_name' => $service->name,
            'duration_minutes' => $service->duration_minutes,
            'buffer_minutes' => $service->buffer_minutes,
            'price_cents' => $service->price_cents,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'blocked_until' => $endsAt->addMinutes($service->buffer_minutes),
            'status' => $status,
            'source' => BookingSource::Bot,
        ]);
    }

    protected function timeOff(?Specialist $specialist, string $localFrom, string $localUntil): TimeOff
    {
        return TimeOff::query()->create([
            'specialist_id' => $specialist?->id,
            'starts_at' => $this->local($localFrom),
            'ends_at' => $this->local($localUntil),
        ]);
    }

    /**
     * Local Berlin times of slots, for readable assertions: ["09:00", "09:30", ...].
     *
     * @param  iterable<Slot>  $slots
     * @return list<string>
     */
    protected function localTimes(iterable $slots, string $format = 'H:i'): array
    {
        $times = [];

        foreach ($slots as $slot) {
            $times[] = $slot->startsAt->setTimezone('Europe/Berlin')->format($format);
        }

        return $times;
    }
}
