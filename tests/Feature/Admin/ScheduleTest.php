<?php

namespace Tests\Feature\Admin;

use App\Enums\Attention;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Filament\Pages\Schedule;
use App\Filament\Schedule\DayView;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Studio;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;
    use Studio;

    private Service $haircut;

    private Specialist $daniel;

    private Specialist $emma;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 11 January 2027, 08:00 in Berlin.
        $this->setUpStudio();
        $this->haircut = $this->service('Haircut', 30);
        $this->daniel = $this->specialist('Daniel', [$this->haircut], sortOrder: 1);
        $this->emma = $this->specialist('Emma', [$this->haircut], [2 => [['10:00', '19:00']]], sortOrder: 2);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array<string, mixed>
     */
    private function column(array $schedule, string $name): array
    {
        foreach ($schedule['columns'] as $column) {
            if ($column['name'] === $name) {
                return $column;
            }
        }

        $this->fail("No column for {$name}.");
    }

    public function test_it_opens_on_today_with_a_column_per_specialist(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 10:00', $this->client('Olivia Brown'));
        // Within working hours, so the "now" line is on the grid.
        $this->travelTo($this->local('2027-01-11 09:40'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Monday, January 11, 2027')
            ->assertSee('Times are Berlin time (Europe/Berlin).')
            ->assertSeeInOrder(['Daniel', 'Emma'])
            ->assertSee('10:00–10:30')
            ->assertSee('Olivia Brown')
            ->assertSee('Now')
            // The legend explains the hatching after a visit and the shading.
            ->assertSee(['Cleanup after a service', 'Break', 'Not working', 'Time off'])
            ->assertDontSee('The studio is closed today');
    }

    public function test_on_a_day_nobody_works_it_opens_on_the_next_working_day_and_says_so(): void
    {
        // Saturday: nobody works at the weekend.
        $this->travelTo($this->local('2027-01-16 12:00'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee('The studio is closed today, Saturday, Jan 16. Showing the next working day.')
            ->assertSee('Monday, January 18, 2027');
    }

    public function test_after_working_hours_it_opens_on_the_next_working_day_and_says_so(): void
    {
        // Monday 18:05: everybody has finished.
        $this->travelTo($this->local('2027-01-11 18:05'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Working hours are over for today, Monday, Jan 11. Showing the next working day.')
            ->assertSee('Tuesday, January 12, 2027');
    }

    public function test_shortly_before_closing_it_stays_on_today(): void
    {
        $this->travelTo($this->local('2027-01-11 17:50'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Monday, January 11, 2027')
            ->assertDontSee('Showing the next working day');
    }

    public function test_a_day_chosen_by_hand_is_shown_even_if_closed(): void
    {
        $this->get('/admin?day=2027-01-17')
            ->assertOk()
            ->assertSee('Sunday, January 17, 2027')
            ->assertSee('Nobody works on this day.')
            ->assertSee('Day off');
    }

    public function test_breaks_days_off_and_time_off_are_shaded_and_labelled(): void
    {
        $this->timeOff($this->daniel, '2027-01-12 15:00', '2027-01-12 18:00')->update(['reason' => 'Dentist']);
        $schedule = app(DayView::class)->build($this->local('2027-01-12 00:00')->setTimezone('Europe/Berlin'));

        // Daniel 9–18 with a break 13–14; Emma 10–19 on Tuesdays. The page shows 9 to 19.
        $this->assertSame(9 * 60, $schedule['start']);
        $this->assertSame(19 * 60, $schedule['end']);
        $this->assertSame(['Break', 'Not working', 'Time off: Dentist'], array_column($this->column($schedule, 'Daniel')['shades'], 'label'));
        // A break looks different from not working.
        $this->assertSame(['break', 'off', 'time-off'], array_column($this->column($schedule, 'Daniel')['shades'], 'kind'));
        $this->assertSame(['Not working'], array_column($this->column($schedule, 'Emma')['shades'], 'label'));

        // On Monday Emma has the day off.
        $monday = app(DayView::class)->build($this->local('2027-01-11 00:00')->setTimezone('Europe/Berlin'));
        $this->assertSame(['Day off'], array_column($this->column($monday, 'Emma')['shades'], 'label'));
    }

    public function test_a_click_on_a_free_time_opens_a_new_booking_for_that_specialist_and_time(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');
        $schedule = app(DayView::class)->build($this->local('2027-01-12 00:00')->setTimezone('Europe/Berlin'));
        $free = array_column($this->column($schedule, 'Daniel')['free'], 'url', 'time');

        $this->assertArrayHasKey('09:45', $free);
        // Taken by the booking, and the lunch break.
        $this->assertArrayNotHasKey('10:00', $free);
        $this->assertArrayNotHasKey('10:15', $free);
        $this->assertArrayNotHasKey('13:00', $free);
        $this->assertStringEndsWith("/admin/bookings/create?specialist={$this->daniel->id}&date=2027-01-12&time=10%3A30", $free['10:30']);

        $this->get('/admin?day=2027-01-12')->assertSee($free['10:30']);
    }

    public function test_no_free_times_in_the_past(): void
    {
        $this->travelTo($this->local('2027-01-11 11:10'));
        $schedule = app(DayView::class)->build($this->local('2027-01-11 00:00')->setTimezone('Europe/Berlin'));
        $times = array_column($this->column($schedule, 'Daniel')['free'], 'time');

        $this->assertSame('11:15', $times[0]);
        $this->assertNotNull($schedule['nowTop']);
    }

    public function test_statuses_differ_by_mark_and_words_not_only_colour(): void
    {
        $this->travelTo($this->local('2027-01-11 16:00'));
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 09:00', status: BookingStatus::Completed);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 10:00', status: BookingStatus::NoShow);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 11:00');
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 17:00')->update(['attention' => Attention::OutsideHours]);
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 12:00', status: BookingStatus::Cancelled);

        $blocks = $this->column(app(DayView::class)->build($this->local('2027-01-11 00:00')->setTimezone('Europe/Berlin')), 'Daniel')['bookings'];

        $this->assertSame(
            [['✓', 'Completed'], ['✕', 'No-show'], ['', 'Not marked yet'], ['⚠', 'Needs attention']],
            array_map(fn (array $block) => [$block['mark'], $block['label']], $blocks),
        );
        // A 30-minute visit is tall enough for two lines.
        $this->assertGreaterThanOrEqual(48, $blocks[0]['height']);

        $this->get('/admin')->assertSee('✓ Completed')->assertSee('✕ No-show')->assertSee('⚠ Needs attention');
    }

    public function test_b12_needs_attention_shows_the_phone_when_the_bot_cannot_reach_the_client(): void
    {
        $client = $this->client('Olivia Brown');
        $client->update(['can_message' => false, 'phone' => '+1 202-555-0199']);
        $unreachable = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00', $client);
        $unreachable->update(['attention' => Attention::Undeliverable]);
        $moved = $this->existingBooking($this->emma, $this->haircut, '2027-01-12 11:00');
        $moved->update(['attention' => Attention::OutsideHours]);

        $this->get('/admin')
            ->assertSee('Needs attention (2)')
            ->assertSee('Client blocked the bot')
            ->assertSee('Phone: <span class="phone">+1 202-555-0199</span>', false)
            ->assertSee("Emma's working hours changed");

        Livewire::test(Schedule::class)
            ->call('markReviewed', $moved->id)
            ->assertNotified('Marked as reviewed');

        $this->assertNull($moved->refresh()->attention);
        $this->assertSame($this->admin->id, EventLog::query()->where('type', EventType::AttentionReviewed)->value('user_id'));
        $this->get('/admin')->assertSee('Needs attention (1)');
    }

    public function test_b15_names_are_shown_as_text(): void
    {
        $this->existingBooking($this->daniel, $this->haircut, '2027-01-11 10:00', $this->client('<script>alert(1)</script>'));

        $this->get('/admin')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->get('/admin/bookings')
            ->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/admin/bookings/'.Booking::query()->value('id'))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_a_switched_off_specialist_shows_only_on_days_with_their_bookings(): void
    {
        $this->existingBooking($this->emma, $this->haircut, '2027-01-12 10:00');
        $this->emma->update(['is_active' => false]);

        $tuesday = app(DayView::class)->build($this->local('2027-01-12 00:00')->setTimezone('Europe/Berlin'));
        $this->assertTrue($this->column($tuesday, 'Emma')['inactive']);
        $this->assertSame([], $this->column($tuesday, 'Emma')['free']);

        $wednesday = app(DayView::class)->build($this->local('2027-01-13 00:00')->setTimezone('Europe/Berlin'));
        $this->assertSame(['Daniel'], array_column($wednesday['columns'], 'name'));
    }
}
