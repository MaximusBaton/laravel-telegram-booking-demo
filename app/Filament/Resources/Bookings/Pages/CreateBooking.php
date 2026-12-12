<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Bot\Notifications;
use App\Enums\BookingSource;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\Bookings\BookingActions;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\StudioTime;
use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateBooking extends CreateRecord
{
    protected static string $resource = BookingResource::class;

    protected static ?string $title = 'New booking';

    protected static bool $canCreateAnother = false;

    public function getSubheading(): string
    {
        return StudioTime::note();
    }

    /**
     * A free time clicked on the schedule: ?specialist=1&date=2027-01-12&time=10:15
     */
    protected function fillForm(): void
    {
        $specialist = request()->integer('specialist');
        $date = request()->string('date')->toString();
        $time = request()->string('time')->toString();

        $this->form->fill([
            'specialist_id' => Specialist::query()->whereKey($specialist)->exists() ? $specialist : null,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null,
            'picked_time' => preg_match('/^\d{2}:\d{2}$/', $time) === 1 ? $time : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $client = Client::query()->whereNull('erased_at')->findOrFail((int) $data['client_id']);
        $service = Service::query()->findOrFail((int) $data['service_id']);
        $specialist = Specialist::query()->findOrFail((int) $data['specialist_id']);

        try {
            $startsAt = app(Availability::class)->instant(BookingActions::day((string) $data['date']), ...BookingActions::clock((string) $data['time']));
            $booking = app(Bookings::class)->book($client, $service, $specialist, $startsAt, BookingSource::Admin, admin: CurrentAdmin::get());
        } catch (BookingRefused $e) {
            Notification::make()->danger()->title('This time cannot be booked')->body($e->refusal->description())->persistent()->send();

            throw new Halt;
        }

        $booking->load('client', 'specialist');
        app(Notifications::class)->bookedByStudio($booking);

        return $booking;
    }

    protected function getCreatedNotificationTitle(): string
    {
        return 'Booking saved';
    }

    protected function getCreatedNotification(): ?Notification
    {
        $record = $this->getRecord();

        return parent::getCreatedNotification()?->body($record instanceof Booking ? e(BookingActions::whoIsTold($record)) : null);
    }

    protected function getRedirectUrl(): string
    {
        return BookingResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
