<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Models\Client;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ClientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            // The bot takes the name from Telegram each time the client writes.
                            ->disabled(fn (?Client $record): bool => $record?->telegram_id !== null)
                            ->helperText(fn (?Client $record): ?string => $record?->telegram_id !== null ? 'Comes from Telegram.' : null),
                        TextInput::make('phone')
                            ->label('Phone number')
                            ->tel()
                            ->maxLength(32)
                            ->helperText('Optional. Only the studio sees it; the bot never asks for it.'),
                        TextEntry::make('telegram')
                            ->label('In the bot')
                            ->state(fn (?Client $record): string => ClientLabels::telegram($record))
                            ->hiddenOn('create'),
                    ]),
            ]);
    }
}
