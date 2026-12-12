<?php

namespace App\Filament\Resources\TimeOffs;

use App\Filament\Resources\TimeOffs\Pages\CreateTimeOff;
use App\Filament\Resources\TimeOffs\Pages\ListTimeOffs;
use App\Filament\Resources\TimeOffs\Schemas\TimeOffForm;
use App\Filament\Resources\TimeOffs\Tables\TimeOffsTable;
use App\Models\TimeOff;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class TimeOffResource extends Resource
{
    protected static ?string $model = TimeOff::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDateRange;

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Time off';

    protected static ?string $modelLabel = 'time off';

    protected static ?string $pluralModelLabel = 'time off';

    protected static ?string $breadcrumb = 'Time off';

    public static function form(Schema $schema): Schema
    {
        return TimeOffForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TimeOffsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTimeOffs::route('/'),
            'create' => CreateTimeOff::route('/create'),
        ];
    }
}
