<?php

namespace App\Filament\Resources\TimeOffs\Pages;

use App\Filament\Resources\TimeOffs\TimeOffResource;
use App\Filament\StudioTime;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTimeOffs extends ListRecords
{
    protected static string $resource = TimeOffResource::class;

    protected static ?string $title = 'Time off';

    public function getSubheading(): string
    {
        return 'Days off, holidays and absences. '.StudioTime::note();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add time off'),
        ];
    }
}
