<?php

namespace Tests\Feature\Admin;

use App\Enums\Attention;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Filament\Resources\TimeOffs\Pages\CreateTimeOff;
use App\Filament\Resources\TimeOffs\Pages\ListTimeOffs;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\TimeOff;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\BotCalls;
use Tests\Support\Studio;
use Tests\TestCase;

/**
 * Closing days in the admin panel: the bookings in them are shown and decided before saving (B10).
 */
class TimeOffAdminTest extends TestCase
{
    use BotCalls;
    use RefreshDatabase;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    private Specialist $emma;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 11 January 2027, 08:00 in Berlin.
        $this->setUpStudio();
        $this->haircut = $this->service('Haircut', 30);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->emma = $this->specialist('Emma', [$this->haircut]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Studio Admin']));
    }

    public function test_the_bookings_in_the_days_are_shown_before_saving_and_can_be_cancelled(): void
    {
        $olivia = $this->client('Olivia Brown', 5200000001);
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $olivia);
        // Emma is not off: her booking is not touched.
        $emmas = $this->existingBooking($this->emma, $this->haircut, '2027-01-13 10:00');

        Livewire::test(CreateTimeOff::class)
            ->fillForm(['specialist_id' => $this->daniel->id, 'from_date' => '2027-01-12', 'until_date' => '2027-01-14'])
            ->assertSee('1 booking, Berlin time:')
            ->assertSee('Wed, Jan 13, 10:00 · Haircut · Daniel · Olivia Brown')
            ->assertSchemaStateSet(['seen' => [$booking->id]])
            ->call('create')
            // A decision is needed first.
            ->assertHasFormErrors(['decision' => 'required'])
            ->fillForm(['decision' => 'cancel', 'reason' => 'Holiday'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Time off saved, 1 booking cancelled');

        $timeOff = TimeOff::query()->sole();
        $this->assertSame($this->daniel->id, $timeOff->specialist_id);
        $this->assertTrue($timeOff->starts_at->equalTo($this->local('2027-01-12 00:00')));
        $this->assertTrue($timeOff->ends_at->equalTo($this->local('2027-01-15 00:00')));
        $this->assertSame('Holiday', $timeOff->reason);
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $emmas->refresh()->status);
        // The reason stays with the studio; the client is told the visit is cancelled.
        $this->assertCount(1, $this->messagesTo(5200000001));
        $this->assertStringNotContainsString('Holiday', $this->messagesTo(5200000001)[0]);
    }

    public function test_kept_bookings_are_marked_for_the_admin(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $this->client('Olivia Brown', 5200000001));

        Livewire::test(CreateTimeOff::class)
            ->fillForm(['from_date' => '2027-01-13', 'until_date' => '2027-01-13', 'decision' => 'keep'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Time off saved, 1 booking kept');

        $this->assertNull(TimeOff::query()->sole()->specialist_id);
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame(Attention::DayClosed, $booking->refresh()->attention);
        $this->assertSame([], $this->messagesTo(5200000001));
    }

    public function test_a_booking_made_while_the_form_was_open_is_shown_first(): void
    {
        $component = Livewire::test(CreateTimeOff::class)
            ->fillForm(['specialist_id' => $this->daniel->id, 'from_date' => '2027-01-13', 'until_date' => '2027-01-13'])
            ->assertSee('No upcoming bookings in this time.');

        // A client books meanwhile.
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 15:00', $this->client('Olivia Brown', 5200000001));

        $component->call('create')
            ->assertNotified('A booking was made meanwhile')
            ->assertSee('Olivia Brown');
        $this->assertSame(0, TimeOff::query()->count());

        $component->fillForm(['decision' => 'cancel'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Time off saved, 1 booking cancelled');
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
    }

    public function test_clients_the_bot_cannot_reach_are_named_with_the_reason_and_phone(): void
    {
        $byPhone = $this->client('Olivia Brown', 5200000001);
        $byPhone->update(['telegram_id' => null, 'phone' => '+1 202-555-0142']);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00', $byPhone);
        $blocked = $this->client('Liam Smith', 5200000002);
        $blocked->update(['can_message' => false]);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 11:00', $blocked);

        Livewire::test(CreateTimeOff::class)
            ->fillForm(['specialist_id' => $this->daniel->id, 'from_date' => '2027-01-13', 'until_date' => '2027-01-13'])
            ->assertSee('Olivia Brown · no Telegram, booked by phone, phone +1 202-555-0142')
            ->assertSee('Liam Smith · blocked the bot, no phone saved')
            ->fillForm(['decision' => 'cancel'])
            ->call('create')
            ->assertNotified(Notification::make()
                ->success()
                ->title('Time off saved, 2 bookings cancelled')
                ->body('The bot cannot reach these clients. Call Olivia Brown at +1 202-555-0142 (no Telegram, booked by phone). Tell Liam Smith yourself (blocked the bot).')
                ->persistent());
    }

    public function test_the_breadcrumbs_say_time_off(): void
    {
        $this->get('/admin/time-offs/create')
            ->assertOk()
            ->assertSee('Time off')
            ->assertDontSee('Time Off');
    }

    public function test_the_hint_names_who_works_again(): void
    {
        Livewire::test(CreateTimeOff::class)
            ->assertSee('The studio works again the day after.')
            ->fillForm(['specialist_id' => $this->daniel->id])
            ->assertSee('Daniel works again the day after.');
    }

    public function test_a_few_hours_off(): void
    {
        $inside = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 14:30');
        $outside = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 16:00');

        Livewire::test(CreateTimeOff::class)
            ->fillForm(['specialist_id' => $this->daniel->id, 'whole_days' => false, 'from_date' => '2027-01-13', 'from_time' => '14:00', 'until_time' => '16:00'])
            ->assertSchemaStateSet(['seen' => [$inside->id]])
            ->fillForm(['decision' => 'keep'])
            ->call('create')
            ->assertHasNoFormErrors();

        $timeOff = TimeOff::query()->sole();
        $this->assertTrue($timeOff->starts_at->equalTo($this->local('2027-01-13 14:00')));
        $this->assertTrue($timeOff->ends_at->equalTo($this->local('2027-01-13 16:00')));
        $this->assertSame(Attention::DayClosed, $inside->refresh()->attention);
        $this->assertNull($outside->refresh()->attention);
    }

    public function test_a_time_skipped_when_the_clocks_go_forward_is_refused(): void
    {
        // 28 March 2027: 02:00 to 03:00 does not exist in Berlin.
        Livewire::test(CreateTimeOff::class)
            ->fillForm(['whole_days' => false, 'from_date' => '2027-03-28', 'from_time' => '02:30', 'until_time' => '04:00'])
            ->assertSee('This time does not exist')
            ->call('create')
            ->assertNotified('This time does not exist');

        $this->assertSame(0, TimeOff::query()->count());
    }

    public function test_removing_time_off_unmarks_the_kept_bookings(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00');

        Livewire::test(CreateTimeOff::class)
            ->fillForm(['specialist_id' => $this->daniel->id, 'from_date' => '2027-01-13', 'until_date' => '2027-01-13', 'decision' => 'keep'])
            ->call('create');
        $this->assertSame(Attention::DayClosed, $booking->refresh()->attention);

        Livewire::test(ListTimeOffs::class)
            ->assertSee('Wed, Jan 13, 2027 (whole day)')
            ->callAction(TestAction::make('remove')->table(TimeOff::query()->sole()))
            ->assertNotified('Time off removed');

        $this->assertSame(0, TimeOff::query()->count());
        $this->assertNull($booking->refresh()->attention);
        $this->assertTrue(EventLog::query()->where('type', EventType::TimeOffRemoved)->exists());
    }

    public function test_a_closed_studio_still_covers_a_booking_after_one_time_off_is_removed(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-13 10:00');
        $this->timeOff(null, '2027-01-13 00:00', '2027-01-14 00:00');
        $daniels = $this->timeOff($this->daniel, '2027-01-13 09:00', '2027-01-13 12:00');
        $booking->update(['attention' => Attention::DayClosed]);

        Livewire::test(ListTimeOffs::class)
            ->callAction(TestAction::make('remove')->table($daniels));

        $this->assertSame(Attention::DayClosed, $booking->refresh()->attention);
    }
}
