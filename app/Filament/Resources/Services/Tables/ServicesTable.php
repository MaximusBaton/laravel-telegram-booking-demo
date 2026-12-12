<?php

namespace App\Filament\Resources\Services\Tables;

use App\Bot\Format;
use App\Models\Service;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ServicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('specialists'))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('duration_minutes')
                    ->label('Length')
                    ->formatStateUsing(fn (int $state): string => Format::duration($state)),
                TextColumn::make('buffer_minutes')
                    ->label('Get ready after')
                    ->formatStateUsing(fn (int $state): string => $state === 0 ? '—' : Format::duration($state)),
                TextColumn::make('price_cents')
                    ->label('Price')
                    ->formatStateUsing(fn (int $state): string => Format::price($state)),
                TextColumn::make('specialists')
                    ->label('Who does it')
                    ->state(fn (Service $record): string => $record->specialists->pluck('name')->join(', '))
                    ->placeholder('Nobody yet'),
                IconColumn::make('is_active')
                    ->label('Bookable')
                    ->boolean(),
            ]);
    }
}
