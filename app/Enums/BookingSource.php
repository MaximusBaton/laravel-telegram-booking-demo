<?php

namespace App\Enums;

/**
 * Where a booking was made. The bot applies the studio's rules for clients; the admin panel does not.
 */
enum BookingSource: string
{
    case Bot = 'bot';
    case Admin = 'admin';
}
