<?php

namespace App\Filament\Resources\Specialists\Schemas;

use App\Filament\StudioTime;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class SpecialistForm
{
    public const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('sort_order')
                            ->label('Position on the schedule')
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('Takes bookings')
                            ->default(true)
                            ->helperText('Switched off, they are not offered in the bot or on the schedule. Their upcoming bookings stay and are listed under Needs attention.')
                            ->columnSpanFull(),
                    ]),
                Section::make('Services')
                    ->schema([
                        CheckboxList::make('services')
                            ->hiddenLabel()
                            ->relationship('services', 'name')
                            ->columns(3),
                    ]),
                Section::make('Working hours')
                    ->description(fn (): string => StudioTime::note().' A gap between two rows on the same day is a break. New hours apply to new bookings; upcoming bookings that no longer fit stay and are listed under Needs attention.')
                    ->schema([
                        Repeater::make('workingHours')
                            ->hiddenLabel()
                            ->relationship('workingHours', fn ($query) => $query->orderBy('weekday')->orderBy('starts_at'))
                            ->columns(3)
                            ->defaultItems(0)
                            ->addActionLabel('Add hours')
                            ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_array($value) && ($problem = self::overlap($value)) !== null) {
                                    $fail($problem);
                                }
                            }])
                            ->schema([
                                Select::make('weekday')
                                    ->label('Day')
                                    ->options(self::WEEKDAYS)
                                    ->required(),
                                Select::make('starts_at')
                                    ->label('From')
                                    ->options(self::times())
                                    ->formatStateUsing(fn (mixed $state): ?string => is_string($state) ? substr($state, 0, 5) : null)
                                    ->required(),
                                Select::make('ends_at')
                                    ->label('Until')
                                    ->options(self::times())
                                    ->formatStateUsing(fn (mixed $state): ?string => is_string($state) ? substr($state, 0, 5) : null)
                                    ->required()
                                    ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                        if (is_string($value) && is_string($get('starts_at')) && $value <= $get('starts_at')) {
                                            $fail('The end must be after the start.');
                                        }
                                    }]),
                            ]),
                    ]),
            ]);
    }

    /**
     * Every quarter of an hour.
     *
     * @return array<string, string>
     */
    private static function times(): array
    {
        $times = [];

        for ($minute = 0; $minute < 24 * 60; $minute += 15) {
            $time = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
            $times[$time] = $time;
        }

        return $times;
    }

    /**
     * @param  array<mixed>  $rows
     */
    private static function overlap(array $rows): ?string
    {
        $byDay = [];

        foreach ($rows as $row) {
            if (is_array($row) && is_numeric($row['weekday'] ?? null) && is_string($row['starts_at'] ?? null) && is_string($row['ends_at'] ?? null)) {
                $byDay[(int) $row['weekday']][] = [substr($row['starts_at'], 0, 5), substr($row['ends_at'], 0, 5)];
            }
        }

        foreach ($byDay as $weekday => $stretches) {
            sort($stretches);

            for ($i = 1; $i < count($stretches); $i++) {
                if ($stretches[$i][0] < $stretches[$i - 1][1]) {
                    return 'Two rows for '.self::WEEKDAYS[$weekday].' overlap.';
                }
            }
        }

        return null;
    }
}
