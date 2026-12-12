<?php

namespace App\Filament\Resources\Services\Pages;

use App\Filament\Resources\Services\ServiceResource;
use Filament\Resources\Pages\EditRecord;

class EditService extends EditRecord
{
    protected static string $resource = ServiceResource::class;

    // Services are switched off, not deleted: bookings refer to them.

    protected function getRedirectUrl(): string
    {
        return ServiceResource::getUrl('index');
    }
}
