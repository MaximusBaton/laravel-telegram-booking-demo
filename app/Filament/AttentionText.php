<?php

namespace App\Filament;

use App\Enums\Attention;
use App\Models\Booking;

/**
 * Why a booking is on the "needs attention" list, in plain words.
 */
final class AttentionText
{
    public static function short(Attention $attention): string
    {
        return match ($attention) {
            Attention::OutsideHours => 'Outside working hours',
            Attention::SpecialistInactive => 'Specialist switched off',
            Attention::DayClosed => 'On a closed day',
            Attention::Undeliverable => 'Bot cannot reach the client',
        };
    }

    public static function explain(Booking $booking): string
    {
        $specialist = $booking->specialist->name;

        return match ($booking->attention) {
            Attention::OutsideHours => "{$specialist}'s working hours changed and this visit is now outside them. Move it, cancel it, or keep it as it is.",
            Attention::SpecialistInactive => "{$specialist} is switched off. Cancel the visit and offer the client another specialist, or switch {$specialist} back on.",
            Attention::DayClosed => 'You closed this day and chose to keep the visit. Make sure someone is there, or cancel it.',
            Attention::Undeliverable => 'The client blocked the bot, so they get no reminders or messages from the studio. Contact them yourself.',
            null => '',
        };
    }
}
