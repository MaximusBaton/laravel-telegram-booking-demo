<?php

namespace Tests\Feature\Booking;

use App\Booking\Appointment;
use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\Refusal;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Models\Service;
use App\Models\Specialist;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Studio;
use Tests\TestCase;

class AvailabilityTest extends TestCase
{
    use RefreshDatabase;
    use Studio;

    private Availability $availability;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->availability = new Availability;
    }

    /**
     * @return list<string>
     */
    private function botTimes(Service $service, ?Specialist $specialist, string $localDate): array
    {
        return $this->localTimes($this->availability->slots(Appointment::of($service), $specialist, CarbonImmutable::parse($localDate), BookingSource::Bot));
    }

    public function test_free_day_is_offered_on_the_bot_grid_around_the_break(): void
    {
        $haircut = $this->service(duration: 60);
        $daniel = $this->specialist('Daniel', [$haircut]);

        $this->assertSame(
            ['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00'],
            $this->botTimes($haircut, $daniel, '2027-01-12'),
        );
    }

    public function test_slots_are_utc_instants(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);

        $first = $this->availability->slots(Appointment::of($haircut), $daniel, CarbonImmutable::parse('2027-01-12'), BookingSource::Bot)[0];

        // 09:00 in Berlin in winter.
        $this->assertSame('2027-01-12 08:00:00', $first->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $first->startsAt->timezoneName);
        $this->assertSame([$daniel->id], $first->specialistIds);
    }

    public function test_b05_the_service_and_its_buffer_must_fit_before_the_break_and_the_end_of_the_day(): void
    {
        // 60 minutes and 15 minutes after it: 12:00 would run to 13:15, into the break; 17:00 to 18:15.
        $coloring = $this->service('Hair coloring', duration: 60, buffer: 15);
        $daniel = $this->specialist('Daniel', [$coloring]);

        $times = $this->botTimes($coloring, $daniel, '2027-01-12');

        $this->assertContains('11:30', $times);
        $this->assertNotContains('12:00', $times);
        $this->assertContains('16:30', $times);
        $this->assertNotContains('17:00', $times);
        $this->assertSame(Refusal::OutsideHours, $this->availability->check($daniel, Appointment::of($coloring), $this->local('2027-01-12 12:00'), BookingSource::Admin));
    }

    public function test_b05_a_service_longer_than_a_stretch_of_working_time_is_never_offered(): void
    {
        $long = $this->service('Hair coloring', duration: 120);
        $daniel = $this->specialist('Daniel', [$long], [2 => [['09:00', '10:30'], ['11:00', '12:00']]]);

        $this->assertSame([], $this->botTimes($long, $daniel, '2027-01-12'));
    }

    public function test_an_existing_booking_blocks_its_time_and_its_buffer(): void
    {
        $coloring = $this->service('Hair coloring', duration: 60, buffer: 15);
        $haircut = $this->service('Haircut', duration: 60);
        $daniel = $this->specialist('Daniel', [$coloring, $haircut]);
        // Busy 10:00 to 11:15.
        $this->existingBooking($daniel, $coloring, '2027-01-12 10:00');

        $times = $this->botTimes($haircut, $daniel, '2027-01-12');

        $this->assertSame(['09:00', '11:30', '12:00'], array_slice($times, 0, 3));
    }

    public function test_the_new_bookings_own_buffer_must_not_run_into_the_next_booking(): void
    {
        $coloring = $this->service('Hair coloring', duration: 60, buffer: 15);
        $daniel = $this->specialist('Daniel', [$coloring]);
        $this->existingBooking($daniel, $coloring, '2027-01-12 10:00');

        // 09:00 would keep Daniel busy until 10:15.
        $this->assertNotContains('09:00', $this->botTimes($coloring, $daniel, '2027-01-12'));
    }

    public function test_a_cancelled_booking_frees_its_time_and_completed_ones_keep_it(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $this->existingBooking($daniel, $haircut, '2027-01-12 10:00', status: BookingStatus::Cancelled);
        $this->existingBooking($daniel, $haircut, '2027-01-12 15:00', status: BookingStatus::Completed);

        $times = $this->botTimes($haircut, $daniel, '2027-01-12');

        $this->assertContains('10:00', $times);
        $this->assertNotContains('15:00', $times);
    }

    public function test_time_off_of_the_specialist_or_the_studio_blocks_time(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $emma = $this->specialist('Emma', [$haircut]);
        $this->timeOff($daniel, '2027-01-12 00:00', '2027-01-13 00:00');
        $this->timeOff(null, '2027-01-13 14:00', '2027-01-14 00:00');

        $this->assertSame([], $this->botTimes($haircut, $daniel, '2027-01-12'));
        $this->assertCount(14, $this->botTimes($haircut, $emma, '2027-01-12'));
        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00'], $this->botTimes($haircut, $emma, '2027-01-13'));
        $this->assertSame(Refusal::Closed, $this->availability->check($emma, Appointment::of($haircut), $this->local('2027-01-13 14:00'), BookingSource::Admin));
    }

    public function test_bot_rules_minimum_notice_and_the_horizon(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $appointment = Appointment::of($haircut);

        // Now is 08:00; at least two hours ahead.
        $this->assertSame('10:00', $this->botTimes($haircut, $daniel, '2027-01-11')[0]);
        $this->assertSame(Refusal::TooSoon, $this->availability->check($daniel, $appointment, $this->local('2027-01-11 09:30'), BookingSource::Bot));

        // At most 30 days ahead: Wednesday 10 February is the last day.
        $this->assertNotSame([], $this->botTimes($haircut, $daniel, '2027-02-10'));
        $this->assertSame([], $this->botTimes($haircut, $daniel, '2027-02-11'));
        $this->assertSame(Refusal::TooFar, $this->availability->check($daniel, $appointment, $this->local('2027-02-11 10:00'), BookingSource::Bot));
    }

    public function test_the_admin_panel_is_not_bound_by_client_rules_but_by_the_calendar(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $appointment = Appointment::of($haircut);
        $slots = $this->availability->slots($appointment, $daniel, CarbonImmutable::parse('2027-01-11'), BookingSource::Admin);

        // Any quarter of an hour, starting right away.
        $this->assertSame(['09:00', '09:15', '09:30', '09:45', '10:00'], array_slice($this->localTimes($slots), 0, 5));
        $this->assertNull($this->availability->check($daniel, $appointment, $this->local('2027-06-01 10:15'), BookingSource::Admin));
        $this->assertSame(Refusal::OffGrid, $this->availability->check($daniel, $appointment, $this->local('2027-01-12 10:15'), BookingSource::Bot));
        $this->assertSame(Refusal::OffGrid, $this->availability->check($daniel, $appointment, $this->local('2027-01-12 10:10'), BookingSource::Admin));
        $this->assertSame(Refusal::InPast, $this->availability->check($daniel, $appointment, $this->local('2027-01-11 07:45'), BookingSource::Admin));
        $this->assertSame(Refusal::OutsideHours, $this->availability->check($daniel, $appointment, $this->local('2027-01-12 13:00'), BookingSource::Admin));
        $this->assertSame(Refusal::OutsideHours, $this->availability->check($daniel, $appointment, $this->local('2027-01-16 10:00'), BookingSource::Admin));
    }

    public function test_bot_grid_step_is_a_setting(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $this->setRules(['bot_slot_step_minutes' => 60]);

        $this->assertSame(['09:00', '10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00'], $this->botTimes($haircut, $daniel, '2027-01-12'));
    }

    public function test_today_and_the_horizon_follow_the_studio_time_zone_not_utc(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        // 23:30 UTC on Monday is already Tuesday 00:30 in Berlin.
        $this->travelTo(CarbonImmutable::parse('2027-01-11 23:30', 'UTC'));

        $this->assertSame('2027-01-12', $this->availability->today()->format('Y-m-d'));
        $this->assertSame('Europe/Berlin', $this->availability->today()->timezoneName);

        $days = $this->availability->days(Appointment::of($haircut), $daniel, CarbonImmutable::parse('2027-01-11'), 3, BookingSource::Bot);
        $this->assertSame(['2027-01-12', '2027-01-13', '2027-01-14'], array_map(fn (CarbonImmutable $day) => $day->format('Y-m-d'), $days));

        // 30 days from Tuesday 12 January in Berlin: Thursday 11 February is still open.
        $this->assertNotSame([], $this->botTimes($haircut, $daniel, '2027-02-11'));
        $this->assertSame([], $this->botTimes($haircut, $daniel, '2027-02-12'));
    }

    public function test_days_with_free_time_skip_weekends_closed_days_and_full_days(): void
    {
        $haircut = $this->service(duration: 60);
        $daniel = $this->specialist('Daniel', [$haircut]);
        $this->timeOff($daniel, '2027-01-13 00:00', '2027-01-14 00:00');

        foreach (['09:00', '10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00'] as $time) {
            $this->existingBooking($daniel, $haircut, "2027-01-14 {$time}");
        }

        $days = $this->availability->days(Appointment::of($haircut), $daniel, CarbonImmutable::parse('2027-01-12'), 3, BookingSource::Bot);

        // Wednesday off, Thursday full, then the weekend.
        $this->assertSame(['2027-01-12', '2027-01-15', '2027-01-18'], array_map(fn (CarbonImmutable $day) => $day->format('Y-m-d'), $days));
    }

    public function test_any_specialist_combines_the_free_times_of_everyone_who_does_the_service(): void
    {
        $haircut = $this->service();
        $manicure = $this->service('Manicure', duration: 45);
        $emma = $this->specialist('Emma', [$haircut], sortOrder: 2);
        $daniel = $this->specialist('Daniel', [$haircut], [2 => [['12:00', '18:00']]], sortOrder: 1);
        $this->specialist('Martin', [$manicure]);
        $this->existingBooking($emma, $haircut, '2027-01-12 12:00');

        $slots = $this->availability->slots(Appointment::of($haircut), null, CarbonImmutable::parse('2027-01-12'), BookingSource::Bot);
        $byTime = array_combine($this->localTimes($slots), array_map(fn ($slot) => $slot->specialistIds, $slots));

        $this->assertSame([$emma->id], $byTime['09:00']);
        $this->assertSame([$daniel->id], $byTime['12:00']);
        // Both free: in the studio's order, Daniel first.
        $this->assertSame([$daniel->id, $emma->id], $byTime['14:00']);
    }

    public function test_inactive_specialists_and_those_who_do_not_do_the_service_are_not_offered(): void
    {
        $haircut = $this->service();
        $manicure = $this->service('Manicure', duration: 45);
        $daniel = $this->specialist('Daniel', [$haircut]);
        $emma = $this->specialist('Emma', [$haircut]);
        $emma->update(['is_active' => false]);

        $this->assertSame([], $this->botTimes($manicure, $daniel, '2027-01-12'));
        $this->assertSame([], $this->botTimes($haircut, $emma, '2027-01-12'));
        $this->assertSame(Refusal::SpecialistUnavailable, $this->availability->check($emma, Appointment::of($haircut), $this->local('2027-01-12 10:00'), BookingSource::Admin));
        $this->assertSame(Refusal::SpecialistUnavailable, $this->availability->check($daniel, Appointment::of($manicure), $this->local('2027-01-12 10:00'), BookingSource::Admin));
    }

    public function test_b01_nearest_free_time_after_a_taken_one(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $this->existingBooking($daniel, $haircut, '2027-01-12 12:00');
        $this->existingBooking($daniel, $haircut, '2027-01-12 14:00');

        $nearest = $this->availability->nearest(Appointment::of($haircut), $daniel, $this->local('2027-01-12 12:00'), BookingSource::Bot);

        $this->assertNotNull($nearest);
        $this->assertSame('2027-01-12 15:00', $nearest->startsAt->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
    }

    public function test_b01_nearest_free_time_moves_on_to_the_next_working_day(): void
    {
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);
        $this->existingBooking($daniel, $haircut, '2027-01-15 17:00');

        $nearest = $this->availability->nearest(Appointment::of($haircut), $daniel, $this->local('2027-01-15 17:00'), BookingSource::Bot);

        $this->assertNotNull($nearest);
        $this->assertSame('2027-01-18 09:00', $nearest->startsAt->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
    }

    public function test_a_moved_booking_does_not_block_itself_and_keeps_its_own_length(): void
    {
        $haircut = $this->service(duration: 60);
        $daniel = $this->specialist('Daniel', [$haircut]);
        $booking = $this->existingBooking($daniel, $haircut, '2027-01-12 10:00');
        $this->existingBooking($daniel, $haircut, '2027-01-12 12:00');
        // The service got longer after the booking was made; the booking keeps its 60 minutes.
        $haircut->update(['duration_minutes' => 90]);

        $times = $this->localTimes($this->availability->slots(Appointment::moving($booking), $daniel, CarbonImmutable::parse('2027-01-12'), BookingSource::Bot));

        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00', '14:00'], array_slice($times, 0, 6));
        $this->assertNotContains('11:30', $times);
    }

    public function test_b06_the_hour_skipped_when_the_clocks_go_forward_is_not_offered(): void
    {
        // Sunday 28 March 2027: 02:00 jumps to 03:00 in Berlin.
        $this->travelTo(CarbonImmutable::parse('2027-03-26 12:00', 'Europe/Berlin'));
        $quick = $this->service('Haircut', duration: 30);
        $night = $this->specialist('Daniel', [$quick], [7 => [['00:00', '05:00']]]);

        $slots = $this->availability->slots(Appointment::of($quick), $night, CarbonImmutable::parse('2027-03-28'), BookingSource::Bot);

        $this->assertSame(['00:00', '00:30', '01:00', '01:30', '03:00', '03:30', '04:00', '04:30'], $this->localTimes($slots));
        // 01:30 is still winter time (UTC+1), 03:00 already summer time (UTC+2): half an hour apart.
        $this->assertSame('00:30', $slots[3]->startsAt->format('H:i'));
        $this->assertSame('01:00', $slots[4]->startsAt->format('H:i'));
    }

    public function test_b06_the_hour_repeated_when_the_clocks_go_back_is_offered_once(): void
    {
        // Sunday 31 October 2027: 03:00 goes back to 02:00 in Berlin, so 02:00 to 03:00 happens twice.
        $this->travelTo(CarbonImmutable::parse('2027-10-29 12:00', 'Europe/Berlin'));
        $quick = $this->service('Haircut', duration: 30);
        $night = $this->specialist('Daniel', [$quick], [7 => [['00:00', '05:00']]]);

        $slots = $this->availability->slots(Appointment::of($quick), $night, CarbonImmutable::parse('2027-10-31'), BookingSource::Bot);
        $times = $this->localTimes($slots);

        $this->assertSame(['00:00', '00:30', '01:00', '01:30', '02:00', '02:30', '03:00', '03:30', '04:00', '04:30'], $times);
        $this->assertSame(array_unique($times), $times);
        // 02:30 is the first one, still summer time (UTC+2); 03:00 is winter time (UTC+1), 90 minutes later.
        $this->assertSame('00:30', $slots[5]->startsAt->format('H:i'));
        $this->assertSame('02:00', $slots[6]->startsAt->format('H:i'));
    }

    public function test_b06_a_wall_clock_time_is_read_as_the_slots_read_it(): void
    {
        $haircut = $this->service('Haircut', duration: 30);
        $night = $this->specialist('Daniel', [$haircut], [7 => [['00:00', '05:00']]]);
        $this->travelTo(CarbonImmutable::parse('2027-10-29 12:00', 'Europe/Berlin'));

        // The repeated 02:30: the first one, in summer time.
        $first = $this->availability->instant(CarbonImmutable::parse('2027-10-31'), 2, 30);
        $this->assertSame('2027-10-31 00:30', $first->format('Y-m-d H:i'));
        // The second one is not on offer, so it cannot be booked either.
        $this->assertNull($this->availability->check($night, Appointment::of($haircut), $first, BookingSource::Admin));
        $this->assertSame(Refusal::OffGrid, $this->availability->check($night, Appointment::of($haircut), $first->addHour(), BookingSource::Admin));
    }

    public function test_b06_a_time_skipped_when_the_clocks_go_forward_is_refused_not_moved(): void
    {
        try {
            $this->availability->instant(CarbonImmutable::parse('2027-03-28'), 2, 30);
            $this->fail('02:30 on 28 March 2027 does not exist in Berlin');
        } catch (BookingRefused $e) {
            $this->assertSame(Refusal::NoSuchTime, $e->refusal);
            $this->assertStringContainsString('clocks go forward', $e->getMessage());
        }

        // The minutes around the gap are fine.
        $this->assertSame('00:59', $this->availability->instant(CarbonImmutable::parse('2027-03-28'), 1, 59)->format('H:i'));
        $this->assertSame('01:00', $this->availability->instant(CarbonImmutable::parse('2027-03-28'), 3, 0)->format('H:i'));
    }

    public function test_b06_working_hours_stay_in_local_time_on_ordinary_days_after_the_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-24 12:00', 'Europe/Berlin'));
        $haircut = $this->service();
        $daniel = $this->specialist('Daniel', [$haircut]);

        $friday = $this->availability->slots(Appointment::of($haircut), $daniel, CarbonImmutable::parse('2027-03-26'), BookingSource::Bot);
        $monday = $this->availability->slots(Appointment::of($haircut), $daniel, CarbonImmutable::parse('2027-03-29'), BookingSource::Bot);

        // 09:00 in Berlin both days: 08:00 UTC before the change, 07:00 UTC after it.
        $this->assertSame('09:00', $this->localTimes($friday)[0]);
        $this->assertSame('09:00', $this->localTimes($monday)[0]);
        $this->assertSame('08:00', $friday[0]->startsAt->format('H:i'));
        $this->assertSame('07:00', $monday[0]->startsAt->format('H:i'));
        $this->assertSame('17:00', $this->localTimes($monday)[count($monday) - 1]);
    }
}
