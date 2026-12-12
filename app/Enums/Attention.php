<?php

namespace App\Enums;

/**
 * Why a booking needs the admin to look at it.
 */
enum Attention: string
{
    // The specialist's hours changed or they were switched off after the booking was made (B11).
    case OutsideHours = 'outside_hours';
    case SpecialistInactive = 'specialist_inactive';
    // The admin closed the day and chose to keep the booking (B10).
    case DayClosed = 'day_closed';
    // The bot could not reach the client: the studio has to tell them itself (B12).
    case Undeliverable = 'undeliverable';
}
