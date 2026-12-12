<?php

namespace Tests\Feature\Admin;

use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Filament\Resources\Bookings\BookingActions;
use App\Filament\Resources\Bookings\Pages\CreateBooking;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\BotCalls;
use Tests\Support\Studio;
use Tests\TestCase;

class BookingsAdminTest extends TestCase
{
    use BotCalls;
    use RefreshDatabase;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    private Client $olivia;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 11 January 2027, 08:00 in Berlin.
        $this->setUpStudio();
        $this->haircut = $this->service('Haircut', 30);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->olivia = $this->client('Olivia Brown', 5200000001);
        $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'Studio Admin']);
        $this->actingAs($this->admin);
    }

    public function test_a_free_time_clicked_on_the_schedule_is_filled_in(): void
    {
        Livewire::withQueryParams(['specialist' => $this->daniel->id, 'date' => '2027-01-12', 'time' => '10:30'])
            ->test(CreateBooking::class)
            ->assertSchemaStateSet(['specialist_id' => $this->daniel->id, 'date' => '2027-01-12', 'picked_time' => '10:30'])
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $this->haircut->id])
            // Once the service is chosen, the time clicked is selected if it is free for it.
            ->assertSchemaStateSet(['time' => '10:30'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->success()->title('Booking saved')->body('The bot tells the client.'));

        $booking = Booking::query()->sole();
        $this->assertTrue($booking->starts_at->equalTo($this->local('2027-01-12 10:30')));
        $this->assertSame(BookingSource::Admin, $booking->source);
        $this->assertSame($this->admin->id, EventLog::query()->where('type', EventType::BookingCreated)->value('user_id'));
        // The client is told in Telegram.
        $this->assertStringContainsString('The studio booked you in', $this->messagesTo(5200000001)[0]);
        $this->assertStringContainsString('Tue, Jan 12, 10:30 (Berlin time)', $this->messagesTo(5200000001)[0]);
    }

    public function test_a_clicked_time_the_service_does_not_fit_is_explained(): void
    {
        $long = $this->service('Hair coloring', 120);
        $this->daniel->services()->attach($long->id);

        // 12:00: two hours do not fit before the lunch break at 13:00.
        Livewire::withQueryParams(['specialist' => $this->daniel->id, 'date' => '2027-01-12', 'time' => '12:00'])
            ->test(CreateBooking::class)
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $long->id])
            ->assertSchemaStateSet(['time' => null])
            ->assertSee('12:00 is not free for this service');
    }

    public function test_a_new_client_by_phone_can_be_added_while_booking(): void
    {
        Livewire::test(CreateBooking::class)
            ->fillForm(['service_id' => $this->haircut->id, 'specialist_id' => $this->daniel->id, 'date' => '2027-01-12', 'time' => '11:00'])
            ->callAction(TestAction::make('createOption')->schemaComponent('client_id'), ['name' => 'Jack Wilson', 'phone' => '+1 202-555-0123'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::query()->where('name', 'Jack Wilson')->sole();
        $this->assertNull($client->telegram_id);
        $this->assertSame('+1 202-555-0123', $client->phone);
        $this->assertSame($client->id, Booking::query()->sole()->client_id);
    }

    public function test_b14_the_admin_cannot_book_a_taken_time(): void
    {
        $component = Livewire::test(CreateBooking::class)
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $this->haircut->id, 'specialist_id' => $this->daniel->id, 'date' => '2027-01-12', 'time' => '10:00']);

        // Someone books it in the bot while the form is open.
        $taken = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        $component->call('create')->assertHasFormErrors(['time']);
        $this->assertSame([$taken->id], Booking::query()->pluck('id')->all());
    }

    public function test_b14_times_outside_hours_are_not_offered(): void
    {
        Livewire::test(CreateBooking::class)
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $this->haircut->id, 'specialist_id' => $this->daniel->id, 'date' => '2027-01-12', 'time' => '13:00'])
            ->call('create')
            ->assertHasFormErrors(['time']);

        $this->assertSame(0, Booking::query()->count());
    }

    public function test_the_admin_is_not_bound_by_the_rules_for_clients(): void
    {
        // Within 2 hours, and the client already has 3 upcoming bookings.
        foreach (['2027-01-13 10:00', '2027-01-14 10:00', '2027-01-15 10:00'] as $time) {
            $this->existingBooking($this->daniel, $this->haircut, $time, $this->olivia);
        }

        Livewire::test(CreateBooking::class)
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $this->haircut->id, 'specialist_id' => $this->daniel->id, 'date' => '2027-01-11', 'time' => '09:00'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(4, Booking::query()->where('client_id', $this->olivia->id)->count());
    }

    public function test_b06_a_time_the_clocks_skip_is_not_offered(): void
    {
        // Sunday 28 March 2027: at 02:00 the clocks go forward to 03:00.
        $night = $this->specialist('Martin', [$this->haircut], [7 => [['01:00', '05:00']]]);

        $component = Livewire::test(CreateBooking::class)
            ->fillForm(['client_id' => $this->olivia->id, 'service_id' => $this->haircut->id, 'specialist_id' => $night->id, 'date' => '2027-03-28']);
        $page = $component->instance();
        $this->assertInstanceOf(CreateBooking::class, $page);
        $select = $page->getSchema('form')?->getComponent('time');
        $this->assertInstanceOf(Select::class, $select);
        $options = array_keys($select->getOptions());

        $this->assertContains('01:30', $options);
        $this->assertContains('03:00', $options);
        $this->assertNotContains('02:30', $options);

        $component->fillForm(['time' => '02:30'])->call('create')->assertHasFormErrors(['time']);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_the_admin_moves_a_booking_and_the_client_is_told(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->olivia);

        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('reschedule', ['date' => '2027-01-12', 'time' => '11:00'])
            ->assertHasNoActionErrors()
            ->assertNotified('Booking moved');

        $this->assertTrue($booking->refresh()->starts_at->equalTo($this->local('2027-01-12 11:00')));
        $this->assertStringContainsString("The studio moved your booking:</b>\n<b>Haircut</b> with Daniel\nFrom: Tue, Jan 12, 10:00 (Berlin time)\nTo: Tue, Jan 12, 11:00 (Berlin time)", $this->messagesTo(5200000001)[0]);
    }

    public function test_b14_the_admin_cannot_move_a_booking_onto_a_taken_time(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->olivia);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 11:00');

        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('reschedule', ['date' => '2027-01-12', 'time' => '11:00'])
            ->assertHasActionErrors(['time']);

        $this->assertTrue($booking->refresh()->starts_at->equalTo($this->local('2027-01-12 10:00')));
        $this->assertSame([], $this->messagesTo(5200000001));
    }

    public function test_the_admin_cancels_a_booking_and_the_client_is_told(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->olivia);

        Livewire::test(ListBookings::class)
            ->callAction(TestAction::make('cancel')->table($booking))
            ->assertNotified('Booking cancelled');

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertStringContainsString('the studio had to cancel your booking', $this->messagesTo(5200000001)[0]);
    }

    public function test_a_client_without_telegram_is_called_by_the_studio(): void
    {
        $byPhone = Client::factory()->byPhone()->create(['name' => 'Ella Novak', 'phone' => '+1 202-555-0104']);
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $byPhone);

        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('cancel')
            ->assertNotified('Booking cancelled');

        $this->assertSame([], $this->botCalls('sendMessage')->all());
        $this->assertSame('This client has no Telegram: booked by phone. Call them at +1 202-555-0104.', BookingActions::whoIsTold($booking->refresh()));
    }

    public function test_a_client_who_blocked_the_bot_is_told_apart_from_one_without_telegram(): void
    {
        $blocked = $this->client('Liam Smith', 5200000002);
        $blocked->update(['can_message' => false]);
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $blocked);

        $this->assertSame('This client blocked the bot. Tell them yourself.', BookingActions::whoIsTold($booking));
    }

    public function test_attendance_is_marked_after_the_visit_has_started(): void
    {
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-08 10:00', $this->olivia);
        $future = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->olivia);

        Livewire::test(ViewBooking::class, ['record' => $future->id])
            ->assertActionHidden('completed')
            ->assertActionHidden('noShow')
            ->assertActionVisible('cancel');

        Livewire::test(ViewBooking::class, ['record' => $past->id])
            ->assertActionHidden('cancel')
            ->assertActionHidden('reschedule')
            ->callAction('noShow')
            ->assertNotified('Marked as no-show');

        $this->assertSame(BookingStatus::NoShow, $past->refresh()->status);
    }

    public function test_the_booking_page_says_whose_time_it_is_and_shows_the_history_in_utc(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->olivia);

        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('reschedule', ['date' => '2027-01-12', 'time' => '11:00']);

        $this->get('/admin/bookings/'.$booking->id)
            ->assertSee('Times are Berlin time (Europe/Berlin).')
            ->assertSee('Tue, Jan 12, 11:00–11:30')
            ->assertSee('Times in the history are UTC.')
            ->assertSee('Jan 11, 2027 07:00 UTC · Moved · by Studio Admin');
    }
}
