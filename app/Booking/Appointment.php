<?php

namespace App\Booking;

use App\Models\Booking;
use App\Models\Service;

/**
 * What is being placed in the calendar: a new booking for a service, or an existing booking being moved.
 */
final readonly class Appointment
{
    private function __construct(
        public Service $service,
        public int $durationMinutes,
        public int $bufferMinutes,
        // The booking being moved: its own current time does not count as taken.
        public ?int $movingBookingId = null,
    ) {}

    public static function of(Service $service): self
    {
        return new self($service, $service->duration_minutes, $service->buffer_minutes);
    }

    /**
     * Keeps the duration and buffer the booking was made with, even if the service changed since.
     */
    public static function moving(Booking $booking): self
    {
        return new self($booking->service, $booking->duration_minutes, $booking->buffer_minutes, $booking->id);
    }

    /**
     * How long the specialist is busy: the service and the buffer after it.
     */
    public function occupiedMinutes(): int
    {
        return $this->durationMinutes + $this->bufferMinutes;
    }
}
