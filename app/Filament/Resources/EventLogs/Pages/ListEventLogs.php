<?php

namespace App\Filament\Resources\EventLogs\Pages;

use App\Filament\Resources\EventLogs\EventLogResource;
use Filament\Resources\Pages\ListRecords;

class ListEventLogs extends ListRecords
{
    protected static string $resource = EventLogResource::class;

    protected static ?string $title = 'Event log';

    public function getSubheading(): string
    {
        return 'Times in the event log are UTC (universal time), not the studio\'s time.';
    }
}
