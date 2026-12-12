<?php

namespace App\Bot;

use App\Jobs\SendTelegramMessage;
use App\Models\Booking;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;

/**
 * Messages sent through the queue: to the studio's chat about what clients did, and to clients
 * about what the studio did.
 */
final class Notifications
{
    public function studio(string $html): void
    {
        $chatId = StudioSettings::current()->notification_chat_id;

        if ($chatId !== null) {
            SendTelegramMessage::dispatch($chatId, $html);
        }
    }

    public function client(Booking $booking, string $html): void
    {
        $telegramId = $booking->client->telegram_id;

        if ($telegramId !== null) {
            SendTelegramMessage::dispatch($telegramId, $html, null, $booking->id);
        }
    }

    public function cancelledByStudio(Booking $booking): void
    {
        $this->client($booking, Texts::cancelledByStudio($booking));
    }

    public function bookedByStudio(Booking $booking): void
    {
        $this->client($booking, Texts::bookedByStudio($booking));
    }

    public function movedByStudio(Booking $booking, CarbonImmutable $from): void
    {
        $this->client($booking, Texts::movedByStudio($booking, $from));
    }
}
