<?php

namespace App\Filament\Resources\Bookings\Schemas;

use App\Bot\Format;
use App\Enums\BookingStatus;
use App\Filament\AttentionText;
use App\Filament\EventLabels;
use App\Filament\Resources\Bookings\BookingLabels;
use App\Filament\StudioTime;
use App\Models\Booking;
use App\Models\EventLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BookingInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make('Visit')
                    ->description(fn (): string => StudioTime::note())
                    ->columns(2)
                    ->schema([
                        TextEntry::make('starts_at')
                            ->label('When')
                            ->state(fn (Booking $record): string => StudioTime::format($record->starts_at).'–'.StudioTime::time($record->ends_at)),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(fn (BookingStatus $state): string => BookingLabels::status($state))
                            ->icon(fn (BookingStatus $state): string => BookingLabels::icon($state))
                            ->color(fn (BookingStatus $state): string => BookingLabels::color($state)),
                        TextEntry::make('service_name')->label('Service'),
                        TextEntry::make('specialist.name')->label('Specialist'),
                        TextEntry::make('price_cents')
                            ->label('Price')
                            ->formatStateUsing(fn (int $state): string => Format::price($state).', paid at the studio'),
                        TextEntry::make('source')
                            ->label('Booked by')
                            ->formatStateUsing(fn ($state): string => BookingLabels::source($state)),
                        TextEntry::make('attention')
                            ->label('Needs attention')
                            ->state(fn (Booking $record): ?string => $record->attention !== null ? AttentionText::explain($record) : null)
                            ->color('warning')
                            ->placeholder('No')
                            ->columnSpanFull(),
                        TextEntry::make('client_confirmed_at')
                            ->label('Client confirmed they will come')
                            ->state(fn (Booking $record): ?string => $record->client_confirmed_at !== null ? 'Yes, '.StudioTime::format($record->client_confirmed_at) : null)
                            ->placeholder('Not yet'),
                    ]),
                Section::make('Client')
                    ->columns(1)
                    ->schema([
                        TextEntry::make('client.name')->label('Name'),
                        TextEntry::make('client.phone')->label('Phone')->placeholder('Not saved'),
                        TextEntry::make('telegram')
                            ->label('Telegram')
                            ->state(fn (Booking $record): string => match (true) {
                                $record->client->telegram_id === null => 'No Telegram: booked by the studio',
                                ! $record->client->can_message => 'The bot cannot reach them (blocked the bot)',
                                default => 'Gets messages from the bot'.($record->client->username !== null ? ' · @'.$record->client->username : ''),
                            }),
                    ]),
                Section::make('History')
                    ->description('Times in the history are UTC.')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('history')
                            ->hiddenLabel()
                            ->state(fn (Booking $record): array => EventLog::query()
                                ->where('booking_id', $record->id)
                                ->with('user')
                                ->orderBy('id')
                                ->get()
                                ->map(fn (EventLog $event): string => $event->created_at->utc()->format('M j, Y H:i').' UTC · '.EventLabels::type($event->type).' · '.EventLabels::by($event))
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('Nothing yet.'),
                    ]),
            ]);
    }
}
