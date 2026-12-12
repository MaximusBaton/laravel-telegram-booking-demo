<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Models\Client;

final class ClientLabels
{
    /**
     * "Yes, @anna_k", "Yes", "Blocked the bot: it cannot write to them" or "No Telegram: booked by phone".
     */
    public static function telegram(?Client $client): string
    {
        return match (true) {
            $client === null, $client->erased_at !== null => '—',
            $client->telegram_id === null => 'No Telegram: booked by phone',
            ! $client->can_message => 'Blocked the bot: it cannot write to them',
            $client->username !== null => 'Yes, @'.$client->username,
            default => 'Yes',
        };
    }
}
