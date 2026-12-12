<?php

namespace Tests\Feature\Booking;

use App\Booking\AffectedBookings;
use App\Booking\AffectedBookingsChanged;
use App\Booking\Appointment;
use App\Booking\Availability;
use App\Booking\TimeOffs;
use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\TimeOff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotCalls;
use Tests\Support\Studio;
use Tests\TestCase;

class TimeOffsTest extends TestCase
{
    use BotCalls;
    use RefreshDatabase;
    use Studio;

    private TimeOffs $timeOffs;

    private Service $haircut;

    private Specialist $daniel;

    private Specialist $emma;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->timeOffs = app(TimeOffs::class);
        $this->haircut = $this->service();
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->emma = $this->specialist('Emma', [$this->haircut]);
    }

    /**
     * @param  list<int>|null  $seen  Default: what the admin is shown right now
     * @return array{TimeOff, Collection<int, Booking>}
     */
    private function closeWednesday(?Specialist $specialist, AffectedBookings $decision, ?array $seen = null): array
    {
        $from = $this->local('2027-01-13 00:00');
        $until = $this->local('2027-01-14 00:00');
        $seen ??= $this->timeOffs->affected($specialist, $from, $until)->modelKeys();

        return $this->timeOffs->close($specialist, $from, $until, 'Training', $decision, array_map(intval(...), $seen));
    }

    public function test_b10_the_admin_sees_the_bookings_in_the_period_before_saving(): void
    {
        $danielWednesday = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00');
        $emmaWednesday = $this->existingBooking($this->emma, $this->haircut, '2027-01-13 15:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-14 10:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 11:00', status: BookingStatus::Cancelled);

        $from = $this->local('2027-01-13 00:00');
        $until = $this->local('2027-01-14 00:00');

        $this->assertSame([$danielWednesday->id], $this->timeOffs->affected($this->daniel, $from, $until)->modelKeys());
        $this->assertSame([$danielWednesday->id, $emmaWednesday->id], $this->timeOffs->affected(null, $from, $until)->modelKeys());
    }

    public function test_b10_closing_a_day_can_cancel_its_bookings_and_tells_the_clients(): void
    {
        $anna = $this->client('Anna', 5100000001);
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $anna);

        [$timeOff, $affected] = $this->closeWednesday($this->daniel, AffectedBookings::Cancel);

        $this->assertSame([$booking->id], $affected->modelKeys());
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame($this->daniel->id, $timeOff->specialist_id);
        $cancelled = EventLog::query()->where('type', EventType::BookingCancelled)->sole();
        $this->assertSame($booking->id, $cancelled->booking_id);
        $this->assertSame('time_off', $cancelled->data['reason'] ?? null);
        $this->assertSame(1, EventLog::query()->where('type', EventType::TimeOffCreated)->count());
        $this->assertCount(1, $this->messagesTo(5100000001));
        $this->assertStringContainsString('the studio had to cancel your booking', $this->messagesTo(5100000001)[0]);
        $this->assertStringContainsString('Wed, Jan 13, 10:00 (Berlin time)', $this->messagesTo(5100000001)[0]);
    }

    public function test_b10_closing_a_day_can_keep_its_bookings_marked_for_attention(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $this->client('Anna', 5100000001));

        $this->closeWednesday(null, AffectedBookings::Keep);

        $booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertSame(Attention::DayClosed, $booking->attention);
        $this->assertSame(1, EventLog::query()->where('type', EventType::BookingKeptOnClosedDay)->count());
        // Nobody is told about a booking that stays.
        $this->assertSame([], $this->messagesTo(5100000001));
    }

    public function test_a_closed_day_offers_no_time_any_more(): void
    {
        $this->closeWednesday(null, AffectedBookings::Cancel);

        $slots = (new Availability)->slots(Appointment::of($this->haircut), null, CarbonImmutable::parse('2027-01-13'), BookingSource::Bot);

        $this->assertSame([], $slots);
    }

    public function test_b10_a_booking_made_after_the_admin_saw_the_list_stops_the_save(): void
    {
        $seen = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00');
        // A client books while the admin is looking at the list with one booking.
        $late = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 15:00');

        try {
            $this->closeWednesday($this->daniel, AffectedBookings::Cancel, [$seen->id]);
            $this->fail('The time off was saved');
        } catch (AffectedBookingsChanged $e) {
            $this->assertSame([$seen->id, $late->id], $e->affected->modelKeys());
        }

        // Nothing was saved or cancelled.
        $this->assertSame(0, TimeOff::query()->count());
        $this->assertSame(BookingStatus::Confirmed, $seen->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $late->refresh()->status);
    }

    public function test_a_booking_the_admin_saw_that_was_cancelled_meanwhile_does_not_stop_the_save(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00');
        $seen = [$booking->id];
        $booking->update(['status' => BookingStatus::Cancelled]);

        [, $affected] = $this->closeWednesday($this->daniel, AffectedBookings::Cancel, $seen);

        $this->assertCount(0, $affected);
        $this->assertSame(1, TimeOff::query()->count());
    }
}
