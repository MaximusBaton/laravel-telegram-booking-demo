<?php

namespace App\Filament;

use App\Models\User;
use Filament\Facades\Filament;
use LogicException;

final class CurrentAdmin
{
    public static function get(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new LogicException('The admin panel is open only to signed-in users.');
        }

        return $user;
    }
}
