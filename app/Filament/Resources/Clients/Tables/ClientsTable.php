<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Enums\BookingStatus;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Schemas\ClientLabels;
use App\Models\Client;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount(['bookings as upcoming_count' => fn (Builder $query) => $query->where('status', BookingStatus::Confirmed)->where('starts_at', '>', CarbonImmutable::now())]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label('Phone number')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('telegram')
                    ->label('In the bot')
                    ->state(fn (Client $record): string => ClientLabels::telegram($record))
                    ->badge()
                    ->color(fn (Client $record): string => match (true) {
                        $record->erased_at !== null => 'gray',
                        $record->canBeMessaged() => 'success',
                        $record->telegram_id !== null => 'danger',
                        default => 'gray',
                    })
                    ->icon(fn (Client $record): ?Heroicon => match (true) {
                        $record->erased_at !== null => null,
                        $record->canBeMessaged() => Heroicon::OutlinedChatBubbleLeftRight,
                        $record->telegram_id !== null => Heroicon::OutlinedNoSymbol,
                        default => Heroicon::OutlinedPhone,
                    }),
                TextColumn::make('upcoming_count')
                    ->label('Upcoming bookings')
                    ->numeric(),
                TextColumn::make('erased_at')
                    ->label('Personal data')
                    ->state(fn (Client $record): ?string => $record->erased_at !== null ? 'Deleted' : null)
                    ->placeholder('Kept')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('unreachable')
                    ->label('No Telegram or blocked the bot')
                    ->query(fn (Builder $query): Builder => $query->where(fn (Builder $query) => $query->whereNull('telegram_id')->orWhere('can_message', false))),
                TernaryFilter::make('erased')
                    ->label('Personal data deleted')
                    ->placeholder('All clients')
                    ->trueLabel('Only deleted')
                    ->falseLabel('Hide deleted')
                    ->default(false)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('erased_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('erased_at'),
                    ),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('bookings')
                        ->label('Bookings')
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->url(fn (Client $record): string => EditClient::bookingsUrl($record)),
                    EditClient::eraseAction(),
                ]),
            ]);
    }
}
