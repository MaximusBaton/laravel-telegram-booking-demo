<?php

namespace Tests\Feature\Admin;

use App\Booking\PersonalData;
use App\Enums\BookingStatus;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\BotCalls;
use Tests\Support\Studio;
use Tests\TestCase;

class ClientsAdminTest extends TestCase
{
    use BotCalls;
    use RefreshDatabase;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 11 January 2027, 08:00 in Berlin.
        $this->setUpStudio();
        $this->haircut = $this->service('Haircut', 30);
        $this->daniel = $this->specialist('Daniel', [$this->haircut]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_a_client_who_calls_is_added_with_a_phone_number(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'Martha Jones', 'phone' => '+1 202-555-0177'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::query()->sole();
        $this->assertSame('+1 202-555-0177', $client->phone);
        $this->assertNull($client->telegram_id);
        $this->assertFalse($client->canBeMessaged());

        Livewire::test(ListClients::class)
            ->assertSee('Martha Jones')
            ->assertSee('No Telegram: booked by phone');
    }

    public function test_the_studio_adds_a_phone_to_a_client_from_the_bot_but_the_name_comes_from_telegram(): void
    {
        $anna = $this->client('Anna', 5200000001);
        $anna->update(['username' => 'anna_k']);

        Livewire::test(EditClient::class, ['record' => $anna->getRouteKey()])
            ->assertSee('Yes, @anna_k')
            ->assertFormFieldIsDisabled('name')
            ->fillForm(['phone' => '+1 202-555-0123'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('+1 202-555-0123', $anna->refresh()->phone);
        $this->assertSame('Anna', $anna->name);
    }

    public function test_deleting_personal_data_says_how_many_bookings_are_cancelled(): void
    {
        $anna = $this->client('Anna', 5200000001);
        $anna->update(['phone' => '+1 202-555-0123']);
        $upcoming = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $anna);
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-05 10:00', $anna, BookingStatus::Completed);

        Livewire::test(EditClient::class, ['record' => $anna->getRouteKey()])
            ->mountAction('erase')
            ->assertMountedActionModalSee('This client has 1 upcoming booking. It will be cancelled')
            ->callMountedAction()
            ->assertNotified('Personal data deleted')
            ->assertRedirect('/admin/clients');

        $anna->refresh();
        $this->assertSame(PersonalData::ERASED_NAME, $anna->name);
        $this->assertNull($anna->telegram_id);
        $this->assertNull($anna->phone);
        $this->assertSame(BookingStatus::Cancelled, $upcoming->refresh()->status);
        $this->assertSame(BookingStatus::Completed, $past->refresh()->status);
        // The bot does not write to a client it is forgetting.
        $this->assertSame([], $this->messagesTo(5200000001));

        // Nothing is left to edit, and the list hides them unless asked.
        $this->get('/admin/clients/'.$anna->id.'/edit')->assertForbidden();
        Livewire::test(ListClients::class)->assertCanNotSeeTableRecords([$anna]);
    }

    public function test_deleting_from_the_list_works_too(): void
    {
        $anna = $this->client('Anna', 5200000001);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('erase')->table($anna))
            ->assertNotified('Personal data deleted');

        $this->assertNotNull($anna->refresh()->erased_at);
    }

    public function test_the_bookings_link_shows_all_of_the_clients_bookings(): void
    {
        $anna = $this->client('Anna', 5200000001);
        $upcoming = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $anna);
        $past = $this->existingBooking($this->daniel, $this->haircut, '2027-01-05 10:00', $anna, BookingStatus::Completed);
        $someoneElses = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 11:00');

        $this->assertStringContainsString('filters', EditClient::bookingsUrl($anna));
        Livewire::test(ListClients::class)->assertTableColumnStateSet('upcoming_count', 1, $anna);

        Livewire::withQueryParams(['filters' => ['client' => ['value' => $anna->id], 'period' => ['value' => 'all']]])
            ->test(ListBookings::class)
            ->assertCanSeeTableRecords([$upcoming, $past])
            ->assertCanNotSeeTableRecords([$someoneElses]);
    }

    public function test_names_are_shown_as_text(): void
    {
        // B15
        $client = $this->client('<b>Bold</b> Anna', 5200000001);

        Livewire::test(ListClients::class)
            ->assertSee('&lt;b&gt;Bold&lt;/b&gt; Anna', false)
            ->assertDontSee('<b>Bold</b>', false);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->mountAction('erase')
            ->assertMountedActionModalSeeHtml('&lt;b&gt;Bold&lt;/b&gt; Anna')
            ->assertMountedActionModalDontSeeHtml('<b>Bold</b>');
    }
}
