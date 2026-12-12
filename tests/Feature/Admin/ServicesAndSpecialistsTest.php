<?php

namespace Tests\Feature\Admin;

use App\Enums\Attention;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Specialists\Pages\EditSpecialist;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\User;
use App\Models\WorkingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Studio;
use Tests\TestCase;

class ServicesAndSpecialistsTest extends TestCase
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
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_a_service_is_created_with_the_price_in_euros(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm([
                'name' => 'Beard trim',
                'price_cents' => '15.50',
                'duration_minutes' => 30,
                'buffer_minutes' => 10,
                'is_active' => true,
                'sort_order' => 3,
                'specialists' => [$this->daniel->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $service = Service::query()->where('name', 'Beard trim')->sole();
        $this->assertSame(1550, $service->price_cents);
        $this->assertSame(10, $service->buffer_minutes);
        $this->assertTrue($service->specialists()->whereKey($this->daniel->id)->exists());
    }

    public function test_a_service_shows_its_price_in_euros(): void
    {
        $this->haircut->update(['price_cents' => 3500]);

        Livewire::test(EditService::class, ['record' => $this->haircut->getRouteKey()])
            ->assertSchemaStateSet(['price_cents' => '35.00']);
    }

    public function test_new_hours_mark_the_bookings_left_outside_them(): void
    {
        // B11: new rules for new bookings; the old ones stay and are marked.
        // Tuesday 16:00 fits now; Daniel then works Tuesdays only until 15:00.
        $late = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 16:00');
        $early = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        Livewire::test(EditSpecialist::class, ['record' => $this->daniel->getRouteKey()])
            ->fillForm(['workingHours' => [
                ['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '15:00'],
            ]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('1 upcoming booking needs attention');

        $this->assertSame(['2 09:00:00 15:00:00'], WorkingHours::query()->get()
            ->map(fn (WorkingHours $hours) => "{$hours->weekday} {$hours->starts_at} {$hours->ends_at}")->all());
        $this->assertSame(Attention::OutsideHours, $late->fresh()?->attention);
        $this->assertNull($early->fresh()?->attention);
    }

    public function test_a_switched_off_specialist_keeps_bookings_marked(): void
    {
        // B11
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 10:00');

        Livewire::test(EditSpecialist::class, ['record' => $this->daniel->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('1 upcoming booking needs attention');

        $this->assertSame(Attention::SpecialistInactive, $booking->fresh()?->attention);
    }

    public function test_a_change_that_keeps_the_hours_marks_nothing(): void
    {
        $booking = $this->existingBooking($this->daniel, $this->haircut, '2027-01-12 16:00');

        Livewire::test(EditSpecialist::class, ['record' => $this->daniel->getRouteKey()])
            ->fillForm(['name' => 'Daniel K.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Daniel K.', $this->daniel->fresh()?->name);
        $this->assertNull($booking->fresh()?->attention);
    }

    public function test_hours_must_end_after_they_start_and_not_overlap(): void
    {
        Livewire::test(EditSpecialist::class, ['record' => $this->daniel->getRouteKey()])
            ->fillForm(['workingHours' => [
                ['weekday' => 1, 'starts_at' => '12:00', 'ends_at' => '10:00'],
            ]])
            ->call('save')
            ->assertSee('The end must be after the start.');

        Livewire::test(EditSpecialist::class, ['record' => $this->daniel->getRouteKey()])
            ->fillForm(['workingHours' => [
                ['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '13:00'],
                ['weekday' => 1, 'starts_at' => '12:00', 'ends_at' => '18:00'],
            ]])
            ->call('save')
            ->assertSee('Two rows for Monday overlap.');

        $this->assertSame(10, WorkingHours::query()->count());
    }
}
