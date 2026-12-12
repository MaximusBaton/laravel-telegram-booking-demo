<?php

namespace App\Booking;

/**
 * What to do with bookings in a period the admin closes.
 */
enum AffectedBookings: string
{
    // Cancel them; the clients are told.
    case Cancel = 'cancel';
    // Keep them, marked for the admin to sort out.
    case Keep = 'keep';
}
