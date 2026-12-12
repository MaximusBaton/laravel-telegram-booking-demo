<?php

namespace Tests\Feature\Booking;

use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Booking\PersonalData;
use App\Booking\Refusal;
use App\Booking\ScheduleChecks;
use App\Enums\Attention;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Enums\UpdateStatus;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\TelegramUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Studio;
use Tests\TestCase;

class StudioActionsTest extends TestCase
{
    use RefreshDatabase;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStudio();
        $this->haircut = $this->service();
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_b11_bookings_outside_new_hours_are_marked_and_kept(): void
    {
        $morning = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 09:00');
        $afternoon = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 15:00');

        // Tuesdays now start at 10.
        $this->daniel->workingHours()->where('weekday', 2)->delete();
        $this->daniel->workingHours()->create(['weekday' => 2, 'starts_at' => '10:00', 'ends_at' => '18:00']);

        $this->assertSame(1, app(ScheduleChecks::class)->recheck($this->daniel));

        $this->assertSame(Attention::OutsideHours, $morning->refresh()->attention);
        $this->assertSame(BookingStatus::Confirmed, $morning->status);
        $this->assertNull($afternoon->refresh()->attention);

        // Hours back as they were: nothing to look at any more.
        $this->daniel->workingHours()->create(['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '10:00']);
        $this->assertSame(0, app(ScheduleChecks::class)->recheck($this->daniel));
        $this->assertNull($morning->refresh()->attention);
    }

    public function test_b11_a_specialist_switched_off_keeps_bookings_marked(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 09:00');
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 09:00', status: BookingStatus::Completed);
        $unreachable = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 09:00');
        $unreachable->update(['attention' => Attention::Undeliverable]);

        $this->daniel->update(['is_active' => false]);
        app(ScheduleChecks::class)->recheck($this->daniel);

        $this->assertSame(Attention::SpecialistInactive, $booking->refresh()->attention);
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertNull($past->refresh()->attention);
        // The bot not reaching the client is still the thing to deal with.
        $this->assertSame(Attention::Undeliverable, $unreachable->refresh()->attention);
    }

    public function test_attendance_is_marked_only_after_the_start(): void
    {
        $bookings = app(Bookings::class);
        $later = $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 10:00');
        $earlier = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 10:00');

        try {
            $bookings->markAttendance($later, BookingStatus::Completed, $this->admin);
            $this->fail('A visit in the future was marked completed.');
        } catch (BookingRefused $e) {
            $this->assertSame(Refusal::NotStarted, $e->refusal);
        }

        $bookings->markAttendance($earlier, BookingStatus::NoShow, $this->admin);
        $this->assertSame(BookingStatus::NoShow, $earlier->refresh()->status);

        // Corrected.
        $bookings->markAttendance($earlier, BookingStatus::Completed, $this->admin);
        $this->assertSame(BookingStatus::Completed, $earlier->refresh()->status);
        $this->assertSame(1, EventLog::query()->where('type', EventType::BookingCompleted)->where('user_id', $this->admin->id)->count());
        $this->assertSame(1, EventLog::query()->where('type', EventType::BookingNoShow)->count());
    }

    public function test_deleting_personal_data_cancels_upcoming_bookings_and_erases_the_person(): void
    {
        $client = Client::factory()->create(['name' => 'Olivia Brown', 'telegram_id' => 5200000001, 'username' => 'olivia', 'phone' => '+1 202-555-0101']);
        $upcoming = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 09:00', $client);
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 09:00', $client, BookingStatus::Completed);
        TelegramUpdate::query()->create(['update_id' => 1, 'type' => 'message', 'from_id' => 5200000001, 'payload' => ['update_id' => 1], 'status' => UpdateStatus::Processed]);
        $data = app(PersonalData::class);

        $this->assertSame(1, $data->upcomingBookings($client));
        $this->assertSame(1, $data->erase($client, $this->admin));

        $client->refresh();
        $this->assertSame(PersonalData::ERASED_NAME, $client->name);
        $this->assertNull($client->telegram_id);
        $this->assertNull($client->username);
        $this->assertNull($client->phone);
        $this->assertNotNull($client->erased_at);
        $this->assertSame(0, TelegramUpdate::query()->count());

        // Its time is free again; the past visit stays, without the person.
        $this->assertSame(BookingStatus::Cancelled, $upcoming->refresh()->status);
        $this->assertSame(BookingStatus::Completed, $past->refresh()->status);
        $this->assertSame($client->id, $past->client_id);
        $this->assertSame(1, EventLog::query()->where('type', EventType::PersonalDataErased)->count());
    }
}
