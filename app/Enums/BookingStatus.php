<?php

namespace App\Enums;

enum BookingStatus: string
{
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
    case NoShow = 'no_show';

    /**
     * Every status but cancelled keeps the specialist's time taken.
     *
     * @return list<self>
     */
    public static function occupying(): array
    {
        return [self::Confirmed, self::Completed, self::NoShow];
    }
}
