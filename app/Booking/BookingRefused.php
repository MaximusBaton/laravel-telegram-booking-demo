<?php

namespace App\Booking;

use RuntimeException;

final class BookingRefused extends RuntimeException
{
    public function __construct(
        public readonly Refusal $refusal,
        // For a taken time: the nearest free one, to offer instead (B01).
        public readonly ?Slot $alternative = null,
    ) {
        parent::__construct($refusal->description());
    }
}
