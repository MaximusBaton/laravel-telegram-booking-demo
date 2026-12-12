<?php

namespace App\Booking;

use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Models\Booking;
use App\Models\Specialist;

/**
 * After a specialist is switched off or their hours change, their upcoming bookings stay as they are,
 * and those that no longer fit are marked for the admin (B11). New bookings follow the new hours anyway.
 */
final class ScheduleChecks
{
    public function __construct(private readonly Availability $availability) {}

    /**
     * Marks or clears "needs attention" on the specialist's upcoming bookings. Returns how many are marked now.
     */
    public function recheck(Specialist $specialist): int
    {
        $specialist = $specialist->fresh() ?? $specialist;
        $marked = 0;

        $bookings = Booking::query()->upcoming()->where('specialist_id', $specialist->id)->with('specialist')->get();

        foreach ($bookings as $booking) {
            // A day closed on purpose or a client the bot cannot reach is a different matter: left as it is.
            if (in_array($booking->attention, [Attention::DayClosed, Attention::Undeliverable], true)) {
                continue;
            }

            $attention = match (true) {
                ! $specialist->is_active => Attention::SpecialistInactive,
                $this->availability->check($specialist, Appointment::moving($booking), $booking->starts_at, BookingSource::Admin) === Refusal::OutsideHours => Attention::OutsideHours,
                default => null,
            };

            if ($booking->attention !== $attention) {
                $booking->update(['attention' => $attention]);
            }

            $marked += $attention !== null ? 1 : 0;
        }

        return $marked;
    }
}
