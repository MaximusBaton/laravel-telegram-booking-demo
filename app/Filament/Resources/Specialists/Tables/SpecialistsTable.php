<?php

namespace App\Filament\Resources\Specialists\Tables;

use App\Models\Specialist;
use App\Models\WorkingHours;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SpecialistsTable
{
    private const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('services', 'workingHours'))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('services')
                    ->state(fn (Specialist $record): string => $record->services->pluck('name')->join(', '))
                    ->placeholder('None')
                    ->wrap(),
                TextColumn::make('hours')
                    ->label('Working hours')
                    ->state(fn (Specialist $record): array => self::hours($record))
                    ->listWithLineBreaks()
                    ->placeholder('None'),
                IconColumn::make('is_active')
                    ->label('Takes bookings')
                    ->boolean(),
            ]);
    }

    /**
     * "Mon 09:00–13:00, 14:00–18:00"
     *
     * @return list<string>
     */
    private static function hours(Specialist $specialist): array
    {
        return array_values($specialist->workingHours
            ->sortBy(fn (WorkingHours $hours) => [$hours->weekday, $hours->starts_at])
            ->groupBy('weekday')
            ->map(fn ($day, $weekday) => self::DAYS[$weekday].' '.$day->map(fn (WorkingHours $hours) => substr($hours->starts_at, 0, 5).'–'.substr($hours->ends_at, 0, 5))->join(', '))
            ->all());
    }
}
