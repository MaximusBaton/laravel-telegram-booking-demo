<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListClients extends ListRecords
{
    protected static string $resource = ClientResource::class;

    public function getSubheading(): string
    {
        return 'Clients join by writing to the bot. Add a client here for bookings taken by phone.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New client'),
        ];
    }
}
