<?php

namespace App\Filament\Resources\EventLogs;

use App\Filament\Resources\EventLogs\Pages\ListEventLogs;
use App\Filament\Resources\EventLogs\Tables\EventLogsTable;
use App\Models\EventLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What happened and who did it. Read only.
 */
class EventLogResource extends Resource
{
    protected static ?string $model = EventLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Event log';

    protected static ?string $modelLabel = 'event';

    protected static ?string $slug = 'event-log';

    protected static ?string $breadcrumb = 'Event log';

    public static function table(Table $table): Table
    {
        return EventLogsTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEventLogs::route('/'),
        ];
    }
}
