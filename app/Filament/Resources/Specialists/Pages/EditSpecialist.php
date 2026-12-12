<?php

namespace App\Filament\Resources\Specialists\Pages;

use App\Booking\ScheduleChecks;
use App\Filament\Resources\Specialists\SpecialistResource;
use App\Models\Specialist;
use App\Models\WorkingHours;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditSpecialist extends EditRecord
{
    protected static string $resource = SpecialistResource::class;

    /** @var list<string> */
    private array $before = [];

    // Specialists are switched off, not deleted: bookings refer to them.

    protected function beforeSave(): void
    {
        $this->before = self::schedule($this->specialist());
    }

    /**
     * Switched off or new hours: upcoming bookings stay, and those that no longer fit are marked (B11).
     */
    protected function afterSave(): void
    {
        $specialist = $this->specialist();

        if (self::schedule($specialist) === $this->before) {
            return;
        }

        $marked = app(ScheduleChecks::class)->recheck($specialist);

        if ($marked > 0) {
            Notification::make()
                ->warning()
                ->title($marked === 1 ? '1 upcoming booking needs attention' : "{$marked} upcoming bookings need attention")
                ->body($specialist->is_active
                    ? 'They are outside the new working hours. They stay booked; you find them on top of the Schedule.'
                    : "{$specialist->name} is switched off. The bookings stay; you find them on top of the Schedule.")
                ->persistent()
                ->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return SpecialistResource::getUrl('index');
    }

    private function specialist(): Specialist
    {
        $record = $this->getRecord();
        assert($record instanceof Specialist);

        return $record;
    }

    /**
     * Whether they work, and when: what decides if a booking still fits.
     *
     * @return list<string>
     */
    private static function schedule(Specialist $specialist): array
    {
        $hours = WorkingHours::query()
            ->where('specialist_id', $specialist->id)
            ->get()
            ->map(fn (WorkingHours $hours) => $hours->weekday.' '.substr($hours->starts_at, 0, 5).'-'.substr($hours->ends_at, 0, 5))
            ->sort()
            ->values()
            ->all();

        return [(Specialist::query()->whereKey($specialist->id)->value('is_active') ? 'active' : 'off'), ...$hours];
    }
}
