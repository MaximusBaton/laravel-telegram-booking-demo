<?php

namespace App\Enums;

/**
 * Who caused an event: a client in the bot, an admin, or the app itself (scheduled tasks).
 */
enum Actor: string
{
    case Client = 'client';
    case Admin = 'admin';
    case System = 'system';
}
