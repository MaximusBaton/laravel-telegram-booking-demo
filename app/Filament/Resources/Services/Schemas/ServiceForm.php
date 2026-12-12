<?php

namespace App\Filament\Resources\Services\Schemas;

use App\Bot\Format;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ServiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->description('Changes apply to new bookings. Bookings already made keep the name, length and price they were made with.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('price_cents')
                            ->label('Price')
                            // The currency sign alone: "€0" without the 0.
                            ->prefix(fn (): string => rtrim(Format::price(0), '0'))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100000)
                            ->step(0.01)
                            ->required()
                            ->helperText('For reference: clients pay at the studio.')
                            // Stored in cents, shown in euros.
                            ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? rtrim(rtrim(number_format(((int) $state) / 100, 2, '.', ''), '0'), '.') : null)
                            ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                        Select::make('duration_minutes')
                            ->label('Length')
                            ->options(self::minutes(range(15, 240, 15)))
                            ->required(),
                        Select::make('buffer_minutes')
                            ->label('Time to get ready after it')
                            ->options([0 => 'None'] + self::minutes([5, 10, 15, 20, 30, 45, 60]))
                            ->default(0)
                            ->required()
                            ->helperText('The specialist takes no other client during this time.'),
                        Toggle::make('is_active')
                            ->label('Clients can book it')
                            ->default(true)
                            ->helperText('Switched off, it is no longer offered. Bookings already made stay.'),
                        TextInput::make('sort_order')
                            ->label('Position in the list')
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                    ]),
                Section::make('Who does it')
                    ->schema([
                        CheckboxList::make('specialists')
                            ->hiddenLabel()
                            ->relationship('specialists', 'name')
                            ->columns(3),
                    ]),
            ]);
    }

    /**
     * @param  list<int>  $values
     * @return array<int, string>
     */
    private static function minutes(array $values): array
    {
        return collect($values)->mapWithKeys(fn (int $minutes) => [$minutes => Format::duration($minutes)])->all();
    }
}
