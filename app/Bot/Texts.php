<?php

namespace App\Bot;

use App\Enums\ReminderKind;
use App\Models\Booking;
use App\Models\Client;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;

/**
 * Texts that describe a booking, shared by the bot, reminders and notifications.
 */
final class Texts
{
    /**
     * "<b>Haircut</b> with Daniel
     * Mon, Dec 14, 10:00 (Berlin time)"
     */
    public static function booking(Booking $booking, ?CarbonImmutable $at = null): string
    {
        return '<b>'.Format::text($booking->service_name).'</b> with '.Format::text($booking->specialist->name)."\n"
            .Format::when($at ?? $booking->starts_at);
    }

    public static function address(): string
    {
        return Format::text(StudioSettings::current()->address);
    }

    public static function priceNote(int $cents): string
    {
        return Format::price($cents).', pay at the studio';
    }

    public static function reminder(Booking $booking, ReminderKind $kind): string
    {
        $intro = $kind === ReminderKind::TwoHours
            ? 'See you soon! Your visit starts in about two hours.'
            : 'A reminder of your visit:';

        return $intro."\n\n".self::booking($booking)."\n".self::address();
    }

    public static function client(Client $client): string
    {
        return Format::text($client->name).($client->username !== null ? ' (@'.Format::text($client->username).')' : '');
    }

    // Messages to the studio's chat.

    public static function studioNew(Booking $booking): string
    {
        return "<b>New booking</b>\n".self::booking($booking)."\nClient: ".self::client($booking->client);
    }

    public static function studioMoved(Booking $booking, CarbonImmutable $from): string
    {
        return "<b>Booking moved</b>\n<b>".Format::text($booking->service_name).'</b> with '.Format::text($booking->specialist->name)
            ."\nFrom: ".Format::when($from)."\nTo: ".Format::when($booking->starts_at)
            ."\nClient: ".self::client($booking->client);
    }

    public static function studioCancelled(Booking $booking): string
    {
        return "<b>Cancelled by the client</b>\n".self::booking($booking)."\nClient: ".self::client($booking->client);
    }

    // Messages to clients about changes the studio made.

    public static function cancelledByStudio(Booking $booking): string
    {
        return "<b>Sorry, the studio had to cancel your booking:</b>\n".self::booking($booking)
            ."\n\nTo pick another time, send /start.";
    }

    public static function bookedByStudio(Booking $booking): string
    {
        return "<b>The studio booked you in:</b>\n".self::booking($booking)."\n".self::address()."\n".self::priceNote($booking->price_cents);
    }

    public static function movedByStudio(Booking $booking, CarbonImmutable $from): string
    {
        return "<b>The studio moved your booking:</b>\n<b>".Format::text($booking->service_name).'</b> with '.Format::text($booking->specialist->name)
            ."\nFrom: ".Format::when($from)."\nTo: ".Format::when($booking->starts_at);
    }
}
