<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Resources\Bookings\BookingActions;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\StudioTime;
use App\Models\Booking;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewBooking extends ViewRecord
{
    protected static string $resource = BookingResource::class;

    public function getTitle(): string|Htmlable
    {
        $booking = $this->getRecord();

        return $booking instanceof Booking ? $booking->service_name.', '.StudioTime::format($booking->starts_at) : 'Booking';
    }

    protected function getHeaderActions(): array
    {
        return BookingActions::all();
    }
}
