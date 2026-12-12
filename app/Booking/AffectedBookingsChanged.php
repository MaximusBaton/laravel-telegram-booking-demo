<?php

namespace App\Booking;

use App\Models\Booking;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * A booking landed in the period after the admin saw the list of affected bookings. Nothing was saved:
 * the admin has to look at the new list (B10).
 */
final class AffectedBookingsChanged extends RuntimeException
{
    /**
     * @param  Collection<int, Booking>  $affected  The list as it is now
     */
    public function __construct(public readonly Collection $affected)
    {
        parent::__construct('New bookings were made in this period while you were looking at it. Review the list again.');
    }
}
