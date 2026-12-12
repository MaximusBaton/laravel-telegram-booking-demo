<?php

namespace App\Filament\Resources\Bookings\Tables;

use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Filament\AttentionText;
use App\Filament\Resources\Bookings\BookingActions;
use App\Filament\Resources\Bookings\BookingLabels;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\StudioTime;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BookingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('client', 'specialist'))
            ->defaultSort('starts_at')
            ->recordUrl(fn (Booking $record): string => BookingResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('starts_at')
                    ->label(fn (): string => 'When ('.StudioTime::label().')')
                    ->formatStateUsing(fn (CarbonImmutable $state): string => StudioTime::format($state))
                    ->sortable(),
                TextColumn::make('service_name')
                    ->label('Service'),
                TextColumn::make('specialist.name')
                    ->label('Specialist'),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->description(fn (Booking $record): ?string => $record->client->phone)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('client', fn (Builder $query) => $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%"))),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (BookingStatus $state): string => BookingLabels::status($state))
                    ->icon(fn (BookingStatus $state): string => BookingLabels::icon($state))
                    ->color(fn (BookingStatus $state): string => BookingLabels::color($state)),
                TextColumn::make('attention')
                    ->label('Needs attention')
                    ->badge()
                    ->color('warning')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->formatStateUsing(fn (Attention $state): string => AttentionText::short($state)),
                TextColumn::make('source')
                    ->label('Booked by')
                    ->formatStateUsing(fn (BookingSource $state): string => BookingLabels::source($state))
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label('When')
                    ->options(['upcoming' => 'Upcoming', 'today' => 'Today', 'past' => 'Past', 'all' => 'Any time'])
                    ->default('upcoming')
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'upcoming' => $query->where('starts_at', '>', CarbonImmutable::now()),
                        'past' => $query->where('starts_at', '<=', CarbonImmutable::now()),
                        'today' => $query
                            ->where('starts_at', '>=', StudioTime::local(CarbonImmutable::now())->startOfDay()->utc())
                            ->where('starts_at', '<', StudioTime::local(CarbonImmutable::now())->startOfDay()->addDay()->utc()),
                        default => $query,
                    }),
                SelectFilter::make('specialist')
                    ->relationship('specialist', 'name'),
                SelectFilter::make('status')
                    ->multiple()
                    ->options(collect(BookingStatus::cases())->mapWithKeys(fn (BookingStatus $status) => [$status->value => BookingLabels::status($status)])->all()),
                SelectFilter::make('source')
                    ->label('Booked by')
                    ->options([BookingSource::Bot->value => BookingLabels::source(BookingSource::Bot), BookingSource::Admin->value => BookingLabels::source(BookingSource::Admin)]),
                SelectFilter::make('client')
                    ->relationship('client', 'name')
                    ->searchable(),
                Filter::make('attention')
                    ->label('Needs attention')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('attention')),
            ])
            ->recordActions([
                ActionGroup::make(BookingActions::all()),
            ]);
    }
}
