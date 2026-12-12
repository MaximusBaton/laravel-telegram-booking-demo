<?php

namespace App\Filament\Pages;

use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Filament\AttentionText;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Schedule\DayView;
use App\Filament\StudioTime;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\StudioSettings;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;

/**
 * The home page of the admin panel: one day, a column per specialist.
 */
class Schedule extends Page
{
    protected string $view = 'filament.pages.schedule';

    protected static ?string $title = 'Schedule';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 1;

    // The local day shown, "2027-01-12". Empty: today, or the next working day.
    #[Url]
    public ?string $day = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $days = app(DayView::class);
        $chosen = self::parseDay($this->day);
        [$day, $note] = $chosen !== null ? [$chosen, null] : $days->defaultDay();
        $schedule = $days->build($day);

        if ($note === null && $schedule['nobodyWorks']) {
            $note = 'Nobody works on this day.';
        }

        return [
            'schedule' => $schedule,
            'note' => $note,
            'zoneNote' => StudioTime::note(),
            'title' => $day->format('l, F j, Y'),
            'previousUrl' => static::getUrl(['day' => $day->subDay()->format('Y-m-d')]),
            'nextUrl' => static::getUrl(['day' => $day->addDay()->format('Y-m-d')]),
            'todayUrl' => static::getUrl(['day' => CarbonImmutable::now(StudioSettings::current()->timezone)->format('Y-m-d')]),
            'dateValue' => $day->format('Y-m-d'),
            'attention' => $this->needsAttention(),
        ];
    }

    /**
     * Upcoming bookings to look at (B10, B11, B12).
     *
     * @return list<array<string, mixed>>
     */
    private function needsAttention(): array
    {
        return array_values(Booking::query()
            ->where('status', BookingStatus::Confirmed)
            ->whereNotNull('attention')
            ->where('starts_at', '>', CarbonImmutable::now())
            ->with('client', 'specialist')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'when' => StudioTime::format($booking->starts_at),
                'what' => $booking->service_name.' with '.$booking->specialist->name,
                'client' => $booking->client->name,
                'reason' => $booking->attention !== null ? AttentionText::short($booking->attention) : '',
                'explain' => AttentionText::explain($booking),
                // The studio has to reach the client itself: the phone, if there is one.
                'phone' => $booking->attention === Attention::Undeliverable ? ($booking->client->phone ?? 'No phone number saved for this client.') : null,
                'url' => BookingResource::getUrl('view', ['record' => $booking]),
            ])
            ->all());
    }

    public function markReviewed(int $bookingId): void
    {
        $booking = Booking::query()->whereNotNull('attention')->find($bookingId);

        if ($booking === null || $booking->attention === null) {
            return;
        }

        $was = $booking->attention;
        $booking->update(['attention' => null]);
        EventLog::record(EventType::AttentionReviewed, Actor::Admin, $booking, data: ['reason' => $was->value], user: CurrentAdmin::get());

        Notification::make()->success()->title('Marked as reviewed')->send();
    }

    private static function parseDay(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, StudioSettings::current()->timezone);

        return $day !== null && $day->format('Y-m-d') === $value ? $day : null;
    }
}
