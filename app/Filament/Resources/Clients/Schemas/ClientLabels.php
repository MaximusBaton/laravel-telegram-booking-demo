<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Models\Client;

final class ClientLabels
{
    /**
     * "@anna_k", "Yes, without a username", "No: the bot cannot reach them" or "No: added by the studio".
     */
    public static function telegram(?Client $client): string
    {
        return match (true) {
            $client === null, $client->erased_at !== null => '—',
            $client->telegram_id === null => 'No: added by the studio',
            ! $client->can_message => 'Blocked the bot: it cannot reach them',
            $client->username !== null => 'Yes, @'.$client->username,
            default => 'Yes',
        };
    }
}
