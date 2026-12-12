<?php

namespace App\Filament\Resources\EventLogs\Tables;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Filament\EventLabels;
use App\Filament\Resources\Bookings\BookingResource;
use App\Models\EventLog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EventLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user', 'client', 'booking'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When (UTC)')
                    ->dateTime('M j, Y H:i', 'UTC')
                    ->suffix(' UTC'),
                TextColumn::make('type')
                    ->label('What happened')
                    ->formatStateUsing(fn (EventType $state): string => EventLabels::type($state)),
                TextColumn::make('actor')
                    ->label('Done')
                    ->state(fn (EventLog $record): string => EventLabels::by($record)),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('booking_id')
                    ->label('Booking')
                    ->state(fn (EventLog $record): ?string => $record->booking !== null ? $record->booking->service_name.', #'.$record->booking->id : null)
                    ->url(fn (EventLog $record): ?string => $record->booking !== null ? BookingResource::getUrl('view', ['record' => $record->booking]) : null)
                    ->placeholder('—'),
                TextColumn::make('data')
                    ->label('Details')
                    ->state(fn (EventLog $record): ?string => EventLabels::details($record->data))
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('What happened')
                    ->multiple()
                    ->options(collect(EventType::cases())->mapWithKeys(fn (EventType $type) => [$type->value => EventLabels::type($type)])->sort()->all()),
                SelectFilter::make('actor')
                    ->label('Done by')
                    ->options([
                        Actor::Client->value => 'The client',
                        Actor::Admin->value => 'The studio',
                        Actor::System->value => 'Automatically',
                    ]),
            ]);
    }
}
