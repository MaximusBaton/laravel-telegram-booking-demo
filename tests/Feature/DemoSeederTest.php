<?php

namespace Tests\Feature;

use App\Booking\Appointment;
use App\Booking\Availability;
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
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-11 08:00', 'Europe/Berlin'));
    }

    public function test_it_seeds_the_studio(): void
    {
        $this->seed(DemoSeeder::class);

        $settings = StudioSettings::current();
        $this->assertSame('Sample Studio', $settings->name);
        $this->assertSame(DemoSeeder::STUDIO_CHAT_ID, $settings->notification_chat_id);
        $this->assertSame(['Haircut', "Women's haircut", 'Manicure', 'Pedicure', 'Hair coloring'], Service::query()->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(['Daniel', 'Emma', 'Martin'], Specialist::query()->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(40, Client::query()->count());
        $this->assertGreaterThan(0, Client::query()->whereNull('telegram_id')->count());
        // The simulator's people start without data.
        $this->assertSame(0, Client::query()->whereBetween('telegram_id', [5100000001, 5100000003])->count());

        $admin = User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole();
        $this->assertTrue($admin->is_admin);
        $this->assertTrue(Hash::check(DemoSeeder::ADMIN_PASSWORD, $admin->password));
        $this->assertSame(0, Client::query()->whereNull('telegram_id')->whereNull('phone')->count());

        // B12: one client blocked the bot; the studio has their phone.
        $unreachable = Booking::query()->where('attention', Attention::Undeliverable)->with('client')->sole();
        $this->assertTrue($unreachable->starts_at->isFuture());
        $this->assertFalse($unreachable->client->can_message);
        $this->assertNotNull($unreachable->client->phone);

        $absence = TimeOff::query()->sole();
        $this->assertSame(DemoSeeder::ABSENT_SPECIALIST, $absence->specialist?->name);
    }

    public function test_bookings_are_valid_and_about_half_the_time_is_taken(): void
    {
        $this->seed(DemoSeeder::class);

        $occupying = Booking::query()->whereIn('status', BookingStatus::occupying())->with('specialist')->get();
        $this->assertGreaterThan(100, $occupying->count());
        $this->assertTrue(Booking::query()->where('starts_at', '<', now())->exists());
        $this->assertTrue(Booking::query()->where('starts_at', '>', now()->addDays(10))->exists());
        $this->assertFalse(Booking::query()->where('starts_at', '>', now())->whereIn('status', [BookingStatus::Completed, BookingStatus::NoShow])->exists());

        // Seen from a moment before all of them, every booking fits its specialist's hours and no other booking.
        $this->travelTo(now()->subDays(8));
        $availability = app(Availability::class);

        foreach ($occupying as $booking) {
            $this->assertNull(
                $availability->check($booking->specialist, Appointment::moving($booking), $booking->starts_at, BookingSource::Admin),
                "Booking {$booking->id} at {$booking->starts_at}",
            );
        }

        $taken = $occupying->sum(fn (Booking $booking) => $booking->starts_at->diffInMinutes($booking->blocked_until));
        $working = 0;

        for ($day = CarbonImmutable::parse('2027-01-04'); $day <= CarbonImmutable::parse('2027-01-25'); $day = $day->addDay()) {
            foreach (Specialist::query()->with('workingHours')->get() as $specialist) {
                foreach ($specialist->workingHours->where('weekday', $day->dayOfWeekIso) as $stretch) {
                    $working += CarbonImmutable::parse($stretch->starts_at)->diffInMinutes(CarbonImmutable::parse($stretch->ends_at));
                }
            }
        }

        $this->assertEqualsWithDelta(0.5, $taken / $working, 0.15);
    }

    public function test_the_bot_has_free_time_to_offer(): void
    {
        $this->seed(DemoSeeder::class);
        $availability = app(Availability::class);

        foreach (Service::all() as $service) {
            $days = $availability->days(Appointment::of($service), null, $availability->today(), 7, BookingSource::Bot);
            $this->assertGreaterThanOrEqual(5, count($days), $service->name);
        }
    }

    public function test_reminders_are_planned_for_upcoming_bookings_of_telegram_clients(): void
    {
        $this->seed(DemoSeeder::class);

        $booking = Booking::query()
            ->where('status', BookingStatus::Confirmed)
            ->where('starts_at', '>', now()->addDays(2))
            ->whereHas('client', fn ($query) => $query->whereNotNull('telegram_id'))
            ->firstOrFail();

        $this->assertSame(2, $booking->reminders()->count());
    }

    public function test_it_refuses_to_run_with_a_real_bot(): void
    {
        config(['telegram.driver' => 'bot']);

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('The seeder ran with a real bot.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('TELEGRAM_DRIVER=fake', $e->getMessage());
        }

        $this->assertDatabaseCount('specialists', 0);
        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_running_it_again_adds_nothing(): void
    {
        $this->seed(DemoSeeder::class);
        $bookings = Booking::query()->count();

        $this->seed(DemoSeeder::class);

        $this->assertSame($bookings, Booking::query()->count());
        $this->assertSame(3, Specialist::query()->count());
    }
}
