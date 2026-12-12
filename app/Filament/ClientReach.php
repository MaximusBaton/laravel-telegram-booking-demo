<?php

namespace App\Filament;

use App\Models\Client;

/**
 * Why the bot cannot write to a client: two different situations for the studio.
 */
final class ClientReach
{
    /**
     * "no Telegram, booked by phone", "blocked the bot", or null when the bot can write to them.
     */
    public static function problem(Client $client): ?string
    {
        return match (true) {
            $client->canBeMessaged() => null,
            $client->telegram_id === null => 'no Telegram, booked by phone',
            default => 'blocked the bot',
        };
    }

    /**
     * "This client blocked the bot." or "This client has no Telegram: booked by phone.", null when reachable.
     */
    public static function sentence(Client $client): ?string
    {
        return match (true) {
            $client->canBeMessaged() => null,
            $client->telegram_id === null => 'This client has no Telegram: booked by phone.',
            default => 'This client blocked the bot.',
        };
    }
}
