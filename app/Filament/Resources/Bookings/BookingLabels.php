<?php

namespace App\Filament\Resources\Bookings;

use App\Enums\BookingSource;
use App\Enums\BookingStatus;

/**
 * Statuses in words and icons, so they differ by more than colour.
 */
final class BookingLabels
{
    public static function status(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Confirmed => 'Booked',
            BookingStatus::Cancelled => 'Cancelled',
            BookingStatus::Completed => 'Completed',
            BookingStatus::NoShow => 'No-show',
        };
    }

    public static function icon(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Confirmed => 'heroicon-o-calendar',
            BookingStatus::Cancelled => 'heroicon-o-x-mark',
            BookingStatus::Completed => 'heroicon-o-check',
            BookingStatus::NoShow => 'heroicon-o-user-minus',
        };
    }

    public static function color(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Confirmed => 'info',
            BookingStatus::Cancelled => 'gray',
            BookingStatus::Completed => 'success',
            BookingStatus::NoShow => 'danger',
        };
    }

    public static function source(BookingSource $source): string
    {
        return $source === BookingSource::Bot ? 'Client, in the bot' : 'Studio';
    }
}
