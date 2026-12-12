<?php

namespace App\Filament\Resources\TimeOffs\Pages;

use App\Booking\AffectedBookings;
use App\Booking\AffectedBookingsChanged;
use App\Booking\BookingRefused;
use App\Booking\TimeOffs;
use App\Filament\ClientReach;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\TimeOffs\Schemas\TimeOffForm;
use App\Filament\Resources\TimeOffs\TimeOffResource;
use App\Filament\StudioTime;
use App\Models\Booking;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class CreateTimeOff extends CreateRecord
{
    protected static string $resource = TimeOffResource::class;

    protected static ?string $title = 'Add time off';

    protected static bool $canCreateAnother = false;

    /** @var Collection<int, Booking>|null */
    private ?Collection $affected = null;

    private ?AffectedBookings $decision = null;

    public function getSubheading(): string
    {
        return StudioTime::note();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            [$specialist, $from, $until] = TimeOffForm::period($data) ?? throw new Halt;
        } catch (BookingRefused $e) {
            Notification::make()->danger()->title('This time does not exist')->body($e->refusal->description())->persistent()->send();

            throw new Halt;
        }

        $seen = array_values(array_map(intval(...), (array) ($data['seen'] ?? [])));
        $decision = AffectedBookings::tryFrom((string) ($data['decision'] ?? '')) ?? AffectedBookings::Keep;
        $reason = trim((string) ($data['reason'] ?? ''));

        try {
            [$timeOff, $affected] = app(TimeOffs::class)->close($specialist, $from, $until, $reason !== '' ? $reason : null, $decision, $seen, CurrentAdmin::get());
        } catch (AffectedBookingsChanged) {
            // Someone booked in the period while the form was open: the list now shows it.
            $this->data['seen'] = TimeOffForm::affectedIds($specialist, $from, $until);
            Notification::make()->warning()->title('A booking was made meanwhile')->body('Check the list of bookings and save again.')->persistent()->send();

            throw new Halt;
        }

        $this->affected = $affected->load('client');
        $this->decision = $decision;

        return $timeOff;
    }

    protected function getCreatedNotificationTitle(): string
    {
        $count = $this->affected?->count() ?? 0;

        return match (true) {
            $count === 0 => 'Time off saved',
            $this->decision === AffectedBookings::Cancel => 'Time off saved, '.($count === 1 ? '1 booking' : "{$count} bookings").' cancelled',
            default => 'Time off saved, '.($count === 1 ? '1 booking' : "{$count} bookings").' kept',
        };
    }

    private function createdNotificationBody(): ?string
    {
        if ($this->affected === null || $this->affected->isEmpty()) {
            return null;
        }

        if ($this->decision !== AffectedBookings::Cancel) {
            return 'They are listed on top of the Schedule under "Needs attention".';
        }

        // The clients the bot cannot reach, by name: the admin calls them.
        $unreachable = $this->affected
            ->reject(fn (Booking $booking) => $booking->client->canBeMessaged())
            ->map(fn (Booking $booking) => ($booking->client->phone !== null
                ? 'Call '.e($booking->client->name).' at '.e($booking->client->phone)
                : 'Tell '.e($booking->client->name).' yourself').' ('.ClientReach::problem($booking->client).').')
            ->values();

        return match (true) {
            $unreachable->isEmpty() => 'The bot told the clients.',
            $unreachable->count() === $this->affected->count() => 'The bot cannot reach these clients. '.$unreachable->join(' '),
            default => 'The bot told the other clients. '.$unreachable->join(' '),
        };
    }

    protected function getCreatedNotification(): ?Notification
    {
        $notification = parent::getCreatedNotification()?->body($this->createdNotificationBody());

        return ($this->affected?->isNotEmpty() ?? false) ? $notification?->persistent() : $notification;
    }

    protected function getRedirectUrl(): string
    {
        return TimeOffResource::getUrl('index');
    }
}
