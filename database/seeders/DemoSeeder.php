<?php

namespace Database\Seeders;

use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\Reminders;
use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\TimeOff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * A fictional studio with bookings around today: the past week and the next two weeks, about half full,
 * so there is always free time to try the bot. The same data on every run.
 */
class DemoSeeder extends Seeder
{
    // The studio's Telegram chat for notifications; the simulator shows it.
    public const STUDIO_CHAT_ID = -1001000000001;

    public const ABSENT_SPECIALIST = 'Emma';

    // The demo's admin. A known password: one more reason this seeder never runs with a real bot.
    public const ADMIN_EMAIL = 'admin@example.com';

    public const ADMIN_PASSWORD = 'password';

    // Name, duration, buffer, price in cents, specialists.
    private const SERVICES = [
        ['Haircut', 30, 0, 3000, ['Daniel', 'Emma']],
        ["Women's haircut", 60, 0, 5500, ['Daniel', 'Emma']],
        ['Manicure', 45, 15, 3500, ['Martin']],
        ['Pedicure', 60, 15, 4500, ['Martin']],
        ['Hair coloring', 120, 15, 11000, ['Emma']],
    ];

    // ISO weekday => working stretches in local time; the gaps are breaks.
    private const HOURS = [
        'Daniel' => [1 => [['09:00', '13:00'], ['14:00', '18:00']], 2 => [['09:00', '13:00'], ['14:00', '18:00']], 3 => [['09:00', '13:00'], ['14:00', '18:00']], 4 => [['09:00', '13:00'], ['14:00', '18:00']], 5 => [['09:00', '13:00'], ['14:00', '18:00']]],
        'Emma' => [2 => [['10:00', '14:00'], ['15:00', '19:00']], 3 => [['10:00', '14:00'], ['15:00', '19:00']], 4 => [['10:00', '14:00'], ['15:00', '19:00']], 5 => [['10:00', '14:00'], ['15:00', '19:00']], 6 => [['10:00', '14:00'], ['15:00', '19:00']]],
        'Martin' => [1 => [['10:00', '13:00'], ['13:30', '18:00']], 3 => [['10:00', '13:00'], ['13:30', '18:00']], 4 => [['10:00', '13:00'], ['13:30', '18:00']], 6 => [['10:00', '15:00']]],
    ];

    private const FIRST_NAMES = ['Olivia', 'Liam', 'Sophie', 'Noah', 'Mia', 'Lucas', 'Chloe', 'Ethan', 'Isabella', 'Leo', 'Hannah', 'Jack', 'Zoe', 'Oscar', 'Lily', 'Felix', 'Clara', 'Max', 'Ella', 'Theo'];

    private const LAST_NAMES = ['Brown', 'Carter', 'Turner', 'Fischer', 'Novak', 'Weber', 'Clarke', 'Rossi', 'Jansen', 'Wilson'];

    // A booking starts at a free half hour this often: about half of the time ends up taken.
    private const FILL = 0.33;

    private Randomizer $random;

    public function run(Availability $availability, Reminders $reminders): void
    {
        // Fictional data, and with a real bot the reminders would go to real Telegram accounts.
        if (config('telegram.driver') !== 'fake') {
            throw new RuntimeException('The demo seeder runs only with TELEGRAM_DRIVER=fake.');
        }

        if (Specialist::query()->exists()) {
            $this->command?->warn('Demo data is already there. To start over: php artisan migrate:fresh --seed');

            return;
        }

        $this->random = new Randomizer(new Mt19937(2027));

        User::query()->create(['name' => 'Studio Admin', 'email' => self::ADMIN_EMAIL, 'password' => self::ADMIN_PASSWORD, 'is_admin' => true]);

        StudioSettings::current()->update(['name' => 'Sample Studio', 'notification_chat_id' => self::STUDIO_CHAT_ID]);

        $specialists = $this->specialists();
        $clients = $this->clients();
        $today = $availability->today();
        $absent = $specialists[self::ABSENT_SPECIALIST];
        $absentDay = $this->absence($absent, $today, $availability);

        for ($offset = -7; $offset <= 14; $offset++) {
            $day = $today->addDays($offset);

            foreach ($specialists as $specialist) {
                if ($specialist->is($absent) && $day->equalTo($absentDay)) {
                    continue;
                }

                foreach ($specialist->workingHours->where('weekday', $day->dayOfWeekIso) as $stretch) {
                    $this->fill($specialist, $day, self::minutes($stretch->starts_at), self::minutes($stretch->ends_at), $clients, $availability, $reminders);
                }
            }
        }

        $this->unreachableClient($clients);
    }

    /**
     * A client who blocked the bot: their next booking is on the Schedule's "needs attention" list (B12),
     * with the phone the studio has for them.
     *
     * @param  list<Client>  $clients
     */
    private function unreachableClient(array $clients): void
    {
        foreach ($clients as $client) {
            $booking = $client->telegram_id === null ? null : Booking::query()
                ->upcoming()
                ->where('client_id', $client->id)
                ->where('starts_at', '>', CarbonImmutable::now()->addDay())
                ->orderBy('starts_at')
                ->first();

            if ($booking !== null) {
                $client->update(['can_message' => false, 'phone' => '+1 202-555-0199']);
                $booking->update(['attention' => Attention::Undeliverable]);

                return;
            }
        }
    }

    /**
     * @return array<string, Specialist>
     */
    private function specialists(): array
    {
        $specialists = [];

        foreach (array_keys(self::HOURS) as $order => $name) {
            $specialist = Specialist::query()->create(['name' => $name, 'sort_order' => $order + 1]);

            foreach (self::HOURS[$name] as $weekday => $stretches) {
                foreach ($stretches as [$from, $until]) {
                    $specialist->workingHours()->create(['weekday' => $weekday, 'starts_at' => $from, 'ends_at' => $until]);
                }
            }

            $specialists[$name] = $specialist;
        }

        foreach (self::SERVICES as $order => [$name, $duration, $buffer, $price, $who]) {
            $service = Service::query()->create([
                'name' => $name,
                'duration_minutes' => $duration,
                'buffer_minutes' => $buffer,
                'price_cents' => $price,
                'sort_order' => $order + 1,
            ]);

            foreach ($who as $specialistName) {
                $specialists[$specialistName]->services()->attach($service->id);
            }
        }

        foreach ($specialists as $specialist) {
            $specialist->load('services', 'workingHours');
        }

        return $specialists;
    }

    /**
     * Forty fictional clients. Most use Telegram; the rest the studio booked by phone.
     *
     * @return list<Client>
     */
    private function clients(): array
    {
        $clients = [];

        foreach (self::FIRST_NAMES as $i => $first) {
            foreach ([0, 5] as $shift) {
                $number = count($clients) + 1;
                $byPhone = $number % 4 === 0;

                $clients[] = Client::query()->create([
                    'name' => $first.' '.self::LAST_NAMES[($i + $shift) % count(self::LAST_NAMES)],
                    // Fictional IDs, away from the simulator's people (51000000xx).
                    'telegram_id' => $byPhone ? null : 5200000000 + $number,
                    // 555-01xx numbers are reserved for fiction.
                    'phone' => $byPhone ? sprintf('+1 202-555-01%02d', $number) : null,
                    'can_message' => ! $byPhone,
                ]);
            }
        }

        return $clients;
    }

    /**
     * The specialist is away for a whole working day next week. Returns that local day.
     */
    private function absence(Specialist $specialist, CarbonImmutable $today, Availability $availability): CarbonImmutable
    {
        $day = $today->addDays(7);

        while (! $specialist->workingHours->contains('weekday', $day->dayOfWeekIso)) {
            $day = $day->addDay();
        }

        TimeOff::query()->create([
            'specialist_id' => $specialist->id,
            'starts_at' => $availability->instant($day, 0, 0),
            'ends_at' => $availability->instant($day->addDay(), 0, 0),
            'reason' => 'Training',
        ]);

        return $day;
    }

    /**
     * Bookings one after another in a working stretch, with free gaps between them.
     *
     * @param  list<Client>  $clients
     */
    private function fill(Specialist $specialist, CarbonImmutable $day, int $from, int $until, array $clients, Availability $availability, Reminders $reminders): void
    {
        $now = CarbonImmutable::now();

        for ($minute = $from; $minute < $until;) {
            $service = $specialist->services->values()->get($this->random->getInt(0, $specialist->services->count() - 1));
            $length = $service->duration_minutes + $service->buffer_minutes;

            if ($minute + $length > $until || $this->random->nextFloat() >= self::FILL) {
                $minute += 30;

                continue;
            }

            try {
                $startsAt = $availability->instant($day, intdiv($minute, 60), $minute % 60);
            } catch (BookingRefused) {
                // A time the clocks skip.
                $minute += 30;

                continue;
            }

            $client = $clients[$this->random->getInt(0, count($clients) - 1)];
            $past = $startsAt < $now;
            $roll = $this->random->getInt(1, 100);
            $status = match (true) {
                $roll <= 7 => BookingStatus::Cancelled,
                $past && $roll <= 14 => BookingStatus::NoShow,
                $past => BookingStatus::Completed,
                default => BookingStatus::Confirmed,
            };
            $endsAt = $startsAt->addMinutes($service->duration_minutes);

            $booking = Booking::query()->create([
                'client_id' => $client->id,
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
                'source' => $client->telegram_id !== null && $roll % 3 !== 0 ? BookingSource::Bot : BookingSource::Admin,
                'cancelled_at' => $status === BookingStatus::Cancelled ? $startsAt->subDays(2)->min($now) : null,
            ]);

            $booking->setRelation('client', $client);
            $reminders->plan($booking);

            // The next booking starts on the half hour.
            $minute = (int) (ceil(($minute + $length) / 30) * 30);
        }
    }

    /**
     * "09:30" or "09:30:00" as minutes after midnight.
     */
    private static function minutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time);

        return (int) $hour * 60 + (int) $minute;
    }
}
