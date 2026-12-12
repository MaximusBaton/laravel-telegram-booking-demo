<?php

namespace App\Booking;

use Carbon\CarbonImmutable;

/**
 * A free start time and the specialists free at it.
 */
final readonly class Slot
{
    /**
     * @param  list<int>  $specialistIds  In the studio's order
     */
    public function __construct(
        public CarbonImmutable $startsAt,
        public array $specialistIds,
    ) {}
}
