<?php

namespace Tests\Feature\Booking;

use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Booking\Refusal;
use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Studio;
use Tests\TestCase;

class BookingsTest extends TestCase
{
    use RefreshDatabase;
    use Studio;

    private Bookings $bookings;

    private Service $haircut;

    private Specialist $daniel;

    private Client $anna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->bookings = app(Bookings::class);
        $this->haircut = $this->service('Haircut', duration: 60, buffer: 15);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->anna = $this->client('Anna');
    }

    private function book(string $localStart, ?Client $client = null, ?Specialist $specialist = null, BookingSource $source = BookingSource::Bot, ?string $requestKey = null, bool $anySpecialist = false): Booking
    {
        return $this->bookings->book(
            $client ?? $this->anna,
            $this->haircut,
            $anySpecialist ? null : ($specialist ?? $this->daniel),
            $this->local($localStart),
            $source,
            $requestKey,
        );
    }

    private function assertRefused(Refusal $expected, Closure $action): BookingRefused
    {
        try {
            $action();
        } catch (BookingRefused $e) {
            $this->assertSame($expected, $e->refusal);

            return $e;
        }

        $this->fail("Expected the booking to be refused: {$expected->value}");
    }

    public function test_a_booking_copies_the_service_and_is_stored_in_utc(): void
    {
        $booking = $this->book('2027-01-12 10:00');

        $this->assertTrue($booking->wasRecentlyCreated);
        $booking->refresh();
        $this->assertSame('Haircut', $booking->service_name);
        $this->assertSame(60, $booking->duration_minutes);
        $this->assertSame(15, $booking->buffer_minutes);
        $this->assertSame(3000, $booking->price_cents);
        $this->assertSame('2027-01-12 09:00:00', $booking->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-12 10:00:00', $booking->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-12 10:15:00', $booking->blocked_until->format('Y-m-d H:i:s'));
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertSame(BookingSource::Bot, $booking->source);

        // Changing the service later does not change the booking.
        $this->haircut->update(['name' => 'Haircut and styling', 'duration_minutes' => 90, 'price_cents' => 4500]);
        $booking->refresh();
        $this->assertSame('Haircut', $booking->service_name);
        $this->assertSame(60, $booking->duration_minutes);
        $this->assertSame(3000, $booking->price_cents);
    }

    public function test_the_event_log_has_utc_times_and_no_personal_data(): void
    {
        $booking = $this->book('2027-01-12 10:00');

        $event = EventLog::query()->sole();
        $this->assertSame(EventType::BookingCreated, $event->type);
        $this->assertSame(Actor::Client, $event->actor);
        $this->assertSame($booking->id, $event->booking_id);
        $this->assertSame($this->anna->id, $event->client_id);
        $this->assertSame('2027-01-12T09:00:00Z', $event->data['starts_at'] ?? null);
        $this->assertStringNotContainsString('Anna', (string) json_encode($event->data));
    }

    public function test_b01_a_taken_time_is_refused_with_the_nearest_free_one(): void
    {
        $this->book('2027-01-12 10:00');

        $refused = $this->assertRefused(Refusal::Taken, fn () => $this->book('2027-01-12 10:00', $this->client('Alex')));

        // Daniel is busy until 11:15; the next time on the half-hour grid is 11:30.
        $this->assertNotNull($refused->alternative);
        $this->assertSame('2027-01-12 11:30', $refused->alternative->startsAt->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_b03_the_same_confirmation_twice_makes_one_booking(): void
    {
        $first = $this->book('2027-01-12 10:00', requestKey: 'tg:5100000001:40');
        $second = $this->book('2027-01-12 10:00', requestKey: 'tg:5100000001:40');

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(1, EventLog::query()->count());
    }

    public function test_b14_the_admin_panel_cannot_book_a_taken_time(): void
    {
        $this->book('2027-01-12 10:00');

        $this->assertRefused(Refusal::Taken, fn () => $this->book('2027-01-12 10:15', $this->client('Alex'), source: BookingSource::Admin));
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_b14_the_admin_panel_cannot_book_outside_hours_or_on_time_off(): void
    {
        $this->timeOff($this->daniel, '2027-01-13 00:00', '2027-01-14 00:00');

        $this->assertRefused(Refusal::OutsideHours, fn () => $this->book('2027-01-12 12:30', source: BookingSource::Admin));
        $this->assertRefused(Refusal::OutsideHours, fn () => $this->book('2027-01-16 10:00', source: BookingSource::Admin));
        $this->assertRefused(Refusal::Closed, fn () => $this->book('2027-01-13 10:00', source: BookingSource::Admin));
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_the_admin_panel_is_not_bound_by_client_rules(): void
    {
        foreach (['2027-01-12 09:00', '2027-01-12 10:30', '2027-01-12 14:00'] as $time) {
            $this->book($time);
        }

        // Within the two-hour notice, a quarter-hour time, beyond 30 days, and a fourth upcoming booking.
        $soon = $this->book('2027-01-11 09:15', source: BookingSource::Admin);
        $far = $this->book('2027-03-01 10:00', source: BookingSource::Admin);

        $this->assertSame(BookingSource::Admin, $soon->source);
        $this->assertSame(5, Booking::query()->where('client_id', $this->anna->id)->count());
        $this->assertSame(Actor::Admin, EventLog::query()->where('booking_id', $far->id)->sole()->actor);
    }

    public function test_bot_rules_notice_horizon_and_grid(): void
    {
        $this->assertRefused(Refusal::TooSoon, fn () => $this->book('2027-01-11 09:30'));
        $this->assertRefused(Refusal::TooFar, fn () => $this->book('2027-02-11 10:00'));
        $this->assertRefused(Refusal::OffGrid, fn () => $this->book('2027-01-12 10:15'));
        $this->assertRefused(Refusal::InPast, fn () => $this->book('2027-01-11 07:00'));
    }

    public function test_a_client_has_at_most_three_upcoming_bookings_in_the_bot(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 10:00', $this->anna, BookingStatus::Completed);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 16:00', $this->anna, BookingStatus::Cancelled);

        foreach (['2027-01-12 09:00', '2027-01-12 10:30', '2027-01-12 14:00'] as $time) {
            $this->book($time);
        }

        // Past and cancelled bookings do not count; the fourth upcoming one does.
        $this->assertRefused(Refusal::LimitReached, fn () => $this->book('2027-01-13 10:00'));
    }

    public function test_an_inactive_service_or_specialist_cannot_be_booked(): void
    {
        $this->daniel->update(['is_active' => false]);
        $this->assertRefused(Refusal::SpecialistUnavailable, fn () => $this->book('2027-01-12 10:00'));

        $this->daniel->update(['is_active' => true]);
        $this->haircut->update(['is_active' => false]);
        $this->assertRefused(Refusal::ServiceUnavailable, fn () => $this->book('2027-01-12 10:00'));
    }

    public function test_any_specialist_takes_the_free_one_with_the_fewest_bookings_that_day(): void
    {
        $emma = $this->specialist('Emma', [$this->haircut], sortOrder: 2);
        $martin = $this->specialist('Martin', [$this->haircut], sortOrder: 3);
        $this->daniel->update(['sort_order' => 1]);
        // Daniel: two bookings on Tuesday, Emma: one, Martin: one but busy at 15:00.
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 09:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 11:00');
        $this->existingBooking($emma, $this->haircut, '2027-01-12 09:00');
        $this->existingBooking($martin, $this->haircut, '2027-01-12 15:00');
        // Bookings on other days do not count.
        $this->existingBooking($emma, $this->haircut, '2027-01-13 09:00');

        $booking = $this->book('2027-01-12 15:00', anySpecialist: true);

        $this->assertSame($emma->id, $booking->specialist_id);
    }

    public function test_any_specialist_keeps_the_studio_order_among_equals(): void
    {
        $emma = $this->specialist('Emma', [$this->haircut], sortOrder: 1);
        $this->daniel->update(['sort_order' => 2]);

        $this->assertSame($emma->id, $this->book('2027-01-12 10:00', anySpecialist: true)->specialist_id);
        // Now Emma has one booking that day and Daniel none.
        $this->assertSame($this->daniel->id, $this->book('2027-01-12 14:00', $this->client('Alex'), anySpecialist: true)->specialist_id);
    }

    public function test_any_specialist_locks_specialists_in_one_order(): void
    {
        // Two "any specialist" bookings at once must lock the same rows in the same order, or each could hold
        // one specialist and wait for the other (a deadlock). Specialists are created out of their ID order
        // in the studio's list, so a lock in the studio's order would differ from the ID order.
        $emma = $this->specialist('Emma', [$this->haircut], sortOrder: 1);
        $martin = $this->specialist('Martin', [$this->haircut], sortOrder: 0);
        $this->daniel->update(['sort_order' => 2]);
        $locks = [];

        DB::listen(function (QueryExecuted $query) use (&$locks) {
            if (str_contains($query->sql, 'for update') && str_contains($query->sql, '`specialists`')) {
                $locks[] = $query->sql;
            }
        });

        $this->book('2027-01-12 10:00', anySpecialist: true);

        // Candidates come in the studio's order (Martin, Emma, Daniel); the lock goes by ID.
        $this->assertSame(["select `id` from `specialists` where `specialists`.`id` in ({$martin->id}, {$emma->id}, {$this->daniel->id}) order by `id` asc for update"], $locks);
    }

    public function test_b06_the_repeated_hour_does_not_allow_two_bookings_at_the_same_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-10-29 12:00', 'Europe/Berlin'));
        $night = $this->specialist('Emma', [$this->haircut], [7 => [['00:00', '06:00']]]);

        $first = $this->book('2027-10-31 02:30', specialist: $night);

        $this->assertRefused(Refusal::Taken, fn () => $this->book('2027-10-31 02:30', $this->client('Alex'), $night));
        // The first 02:30 is 00:30 UTC. The second 02:30 (01:30 UTC) is never offered, and asking for it
        // directly is refused too, so there are never two bookings at "02:30".
        $this->assertSame('2027-10-31 00:30', $first->starts_at->format('Y-m-d H:i'));
        $this->assertRefused(Refusal::OffGrid, fn () => $this->bookings->book($this->client('Maria'), $this->haircut, $night, CarbonImmutable::parse('2027-10-31 01:30', 'UTC'), BookingSource::Admin));
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_b06_a_booking_made_before_the_clocks_change_keeps_its_local_time(): void
    {
        // Booked on Friday in winter time for Monday in summer time.
        $this->travelTo(CarbonImmutable::parse('2027-03-26 12:00', 'Europe/Berlin'));

        $friday = $this->book('2027-03-26 16:00');
        $monday = $this->book('2027-03-29 10:00');

        $this->assertSame('15:00', $friday->refresh()->starts_at->format('H:i'));
        $this->assertSame('08:00', $monday->refresh()->starts_at->format('H:i'));
        $this->assertSame('10:00', $monday->starts_at->setTimezone('Europe/Berlin')->format('H:i'));
    }

    public function test_b07_rescheduling_moves_the_booking_and_frees_the_old_time(): void
    {
        $booking = $this->book('2027-01-12 10:00');

        $moved = $this->bookings->reschedule($booking, $this->local('2027-01-13 15:00'), BookingSource::Bot);

        $this->assertSame($booking->id, $moved->id);
        $this->assertSame('2027-01-13 15:00', $moved->refresh()->starts_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertSame('2027-01-13 16:15', $moved->blocked_until->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertSame(1, Booking::query()->count());
        // The old time is free for someone else now.
        $this->book('2027-01-12 10:00', $this->client('Alex'));

        $event = EventLog::query()->where('type', EventType::BookingRescheduled)->sole();
        $this->assertEquals(['from' => '2027-01-12T09:00:00Z', 'to' => '2027-01-13T14:00:00Z'], $event->data);
    }

    public function test_b07_when_the_new_time_is_taken_the_old_booking_stays_as_it_was(): void
    {
        $booking = $this->book('2027-01-12 10:00');
        $this->book('2027-01-13 15:00', $this->client('Alex'));

        $this->assertRefused(Refusal::Taken, fn () => $this->bookings->reschedule($booking, $this->local('2027-01-13 15:00'), BookingSource::Bot));

        $booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertSame('2027-01-12 10:00', $booking->starts_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        // And its time is still taken.
        $this->assertRefused(Refusal::Taken, fn () => $this->book('2027-01-12 10:00', $this->client('Maria')));
    }

    public function test_rescheduling_to_a_time_overlapping_the_clients_own_old_booking_is_allowed(): void
    {
        // 10:00 to 11:15 busy; 30 minutes later overlaps it.
        $booking = $this->book('2027-01-12 10:00');

        $this->bookings->reschedule($booking, $this->local('2027-01-12 10:30'), BookingSource::Bot);

        $this->assertSame('10:30', $booking->refresh()->starts_at->setTimezone('Europe/Berlin')->format('H:i'));
    }

    public function test_rescheduling_does_not_count_towards_the_limit_of_upcoming_bookings(): void
    {
        $bookings = [];

        foreach (['2027-01-12 09:00', '2027-01-12 10:30', '2027-01-12 14:00'] as $time) {
            $bookings[] = $this->book($time);
        }

        $this->bookings->reschedule($bookings[2], $this->local('2027-01-14 14:00'), BookingSource::Bot);

        $this->assertSame('2027-01-14', $bookings[2]->refresh()->starts_at->format('Y-m-d'));
    }

    public function test_rescheduling_keeps_the_length_the_booking_was_made_with(): void
    {
        $booking = $this->book('2027-01-12 10:00');
        $this->haircut->update(['duration_minutes' => 120]);

        $this->bookings->reschedule($booking, $this->local('2027-01-12 11:30'), BookingSource::Bot);

        $booking->refresh();
        $this->assertSame('12:30', $booking->ends_at->setTimezone('Europe/Berlin')->format('H:i'));
        $this->assertSame('12:45', $booking->blocked_until->setTimezone('Europe/Berlin')->format('H:i'));
    }

    public function test_rescheduling_to_the_same_time_changes_nothing(): void
    {
        $booking = $this->book('2027-01-12 10:00');

        $this->bookings->reschedule($booking, $this->local('2027-01-12 10:00'), BookingSource::Bot);

        $this->assertSame(0, EventLog::query()->where('type', EventType::BookingRescheduled)->count());
    }

    public function test_rescheduling_resets_the_clients_confirmation_and_problems_with_the_old_time(): void
    {
        $booking = $this->book('2027-01-12 10:00');
        $booking->update(['client_confirmed_at' => CarbonImmutable::now(), 'attention' => Attention::OutsideHours]);

        $this->bookings->reschedule($booking, $this->local('2027-01-12 14:00'), BookingSource::Admin);

        $booking->refresh();
        $this->assertNull($booking->client_confirmed_at);
        $this->assertNull($booking->attention);
    }

    public function test_b13_the_bot_cannot_move_or_cancel_a_booking_close_to_its_start_but_the_admin_can(): void
    {
        // Now is 08:00; the booking at 10:30 starts in two and a half hours, inside the three-hour deadline.
        $booking = $this->book('2027-01-11 10:30');

        $this->assertRefused(Refusal::TooLateToChange, fn () => $this->bookings->reschedule($booking, $this->local('2027-01-12 10:00'), BookingSource::Bot));
        $this->assertRefused(Refusal::TooLateToChange, fn () => $this->bookings->cancel($booking, BookingSource::Bot));
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);

        $this->bookings->cancel($booking, BookingSource::Admin);
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
    }

    public function test_cancelling_frees_the_time_and_cancelling_again_changes_nothing(): void
    {
        $booking = $this->book('2027-01-12 10:00');

        $this->bookings->cancel($booking, BookingSource::Bot);
        $this->bookings->cancel($booking, BookingSource::Bot);

        $booking->refresh();
        $this->assertSame(BookingStatus::Cancelled, $booking->status);
        $this->assertNotNull($booking->cancelled_at);
        $this->assertSame(1, EventLog::query()->where('type', EventType::BookingCancelled)->count());
        $this->book('2027-01-12 10:00', $this->client('Alex'));
    }

    public function test_past_or_finished_bookings_cannot_be_moved_or_cancelled(): void
    {
        $done = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 10:00', $this->anna, BookingStatus::Completed);
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 14:00', $this->anna);

        $this->assertRefused(Refusal::NotChangeable, fn () => $this->bookings->cancel($done, BookingSource::Admin));
        $this->assertRefused(Refusal::NotChangeable, fn () => $this->bookings->reschedule($past, $this->local('2027-01-12 10:00'), BookingSource::Admin));
    }
}
