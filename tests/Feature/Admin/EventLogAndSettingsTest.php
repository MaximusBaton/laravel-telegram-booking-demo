<?php

namespace Tests\Feature\Admin;

use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\EventType;
use App\Filament\Pages\StudioSettingsPage;
use App\Filament\Resources\EventLogs\Pages\ListEventLogs;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Studio;
use Tests\TestCase;

class EventLogAndSettingsTest extends TestCase
{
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
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Studio Admin']));
    }

    public function test_the_event_log_is_in_utc_and_says_so(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $this->client('<i>Olivia</i>'));
        EventLog::record(EventType::BookingCreated, Actor::Client, $booking, data: ['starts_at' => $booking->starts_at->toIso8601ZuluString()]);

        Livewire::test(ListEventLogs::class)
            ->assertSee('Times in the event log are UTC')
            ->assertSee('When (UTC)')
            // 08:00 in Berlin is 07:00 UTC; the booking at 10:00 Berlin time is 09:00 UTC.
            ->assertSee('Jan 11, 2027 07:00 UTC')
            ->assertSee('Time: Jan 12, 2027 09:00 UTC')
            ->assertSee('Booked')
            ->assertSee('by the client')
            // B15: a name with HTML is shown as text.
            ->assertSee('&lt;i&gt;Olivia&lt;/i&gt;', false)
            ->assertDontSee('<i>Olivia</i>', false);
    }

    public function test_the_event_log_cannot_be_changed(): void
    {
        $this->get('/admin/event-log')->assertOk();
        $this->get('/admin/event-log/create')->assertNotFound();
    }

    public function test_settings_are_saved(): void
    {
        Livewire::test(StudioSettingsPage::class)
            ->assertSchemaStateSet(['name' => 'Sample Studio', 'timezone' => 'Europe/Berlin', 'bot_slot_step_minutes' => 30])
            ->fillForm([
                'name' => 'Corner Studio',
                'min_notice_minutes' => 60,
                'bot_slot_step_minutes' => 15,
                'max_future_bookings' => 5,
                'notification_chat_id' => '-1001234567890',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Settings saved');

        $settings = StudioSettings::current();
        $this->assertSame('Corner Studio', $settings->name);
        $this->assertSame(60, $settings->min_notice_minutes);
        $this->assertSame(15, $settings->bot_slot_step_minutes);
        $this->assertSame(5, $settings->max_future_bookings);
        $this->assertSame(-1001234567890, $settings->notification_chat_id);
    }

    public function test_settings_are_checked(): void
    {
        Livewire::test(StudioSettingsPage::class)
            ->fillForm(['name' => '', 'timezone' => 'Mars/Olympus', 'max_days_ahead' => 0])
            ->call('save')
            ->assertHasFormErrors(['name' => 'required', 'timezone', 'max_days_ahead']);

        $this->assertSame('Sample Studio', StudioSettings::current()->name);
    }

    public function test_a_new_time_zone_marks_bookings_now_outside_working_hours(): void
    {
        // 09:00 in Berlin is 03:00 in New York: before Daniel starts there.
        $early = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 09:00');
        // 17:00 in Berlin is 11:00 in New York: still inside.
        $late = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 17:00');

        Livewire::test(StudioSettingsPage::class)
            ->fillForm(['timezone' => 'America/New_York'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('1 upcoming booking needs attention');

        $this->assertSame(Attention::OutsideHours, $early->refresh()->attention);
        $this->assertNull($late->refresh()->attention);
    }
}
