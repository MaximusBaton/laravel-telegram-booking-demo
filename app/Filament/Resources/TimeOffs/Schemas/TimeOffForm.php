<?php

namespace App\Filament\Resources\TimeOffs\Schemas;

use App\Booking\AffectedBookings;
use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\TimeOffs;
use App\Filament\ClientReach;
use App\Filament\StudioTime;
use App\Models\Booking;
use App\Models\Specialist;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Closing a period. The bookings in it are listed before saving, and the admin decides what happens to them (B10).
 */
class TimeOffForm
{
    public static function configure(Schema $schema): Schema
    {
        // Every change to the period refreshes the list and remembers which bookings the admin was shown.
        $refresh = fn (Get $get, Set $set) => $set('seen', self::affectedIds(...(self::period(self::state($get), quiet: true) ?? [null, null, null])));

        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        Select::make('specialist_id')
                            ->label('Who is off')
                            ->options(fn () => Specialist::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'id'))
                            ->placeholder('Whole studio')
                            ->helperText('Leave empty to close the whole studio.')
                            ->live()
                            ->afterStateUpdated($refresh),
                        Toggle::make('whole_days')
                            ->label('Whole days')
                            ->default(true)
                            ->inline(false)
                            ->live()
                            ->afterStateUpdated($refresh),
                        DatePicker::make('from_date')
                            ->label(fn (Get $get) => $get('whole_days') ? 'First day' : 'Day')
                            ->native(false)
                            ->displayFormat('D, M j, Y')
                            ->required()
                            ->live()
                            ->afterStateUpdated($refresh),
                        DatePicker::make('until_date')
                            ->label('Last day')
                            ->helperText(fn (Get $get): string => (self::specialist($get('specialist_id'))->name ?? 'The studio').' works again the day after.')
                            ->native(false)
                            ->displayFormat('D, M j, Y')
                            ->afterOrEqual('from_date')
                            ->validationMessages(['after_or_equal' => 'The last day cannot be before the first day.'])
                            ->visible(fn (Get $get) => (bool) $get('whole_days'))
                            ->required()
                            ->live()
                            ->afterStateUpdated($refresh),
                        Select::make('from_time')
                            ->label(fn () => 'From ('.StudioTime::label().')')
                            ->options(self::times())
                            ->hidden(fn (Get $get) => (bool) $get('whole_days'))
                            ->required()
                            ->live()
                            ->afterStateUpdated($refresh),
                        Select::make('until_time')
                            ->label(fn () => 'Until ('.StudioTime::label().')')
                            ->options(self::times())
                            ->hidden(fn (Get $get) => (bool) $get('whole_days'))
                            ->required()
                            ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                if (is_string($value) && is_string($get('from_time')) && $value <= $get('from_time')) {
                                    $fail('The end must be after the start.');
                                }
                            }])
                            ->live()
                            ->afterStateUpdated($refresh),
                        TextInput::make('reason')
                            ->label('Reason')
                            ->placeholder('Holiday, training, …')
                            ->helperText('Shown on the schedule. Clients do not see it.')
                            ->maxLength(100)
                            ->columnSpanFull(),
                    ]),
                Section::make('Bookings in this time')
                    ->schema([
                        Hidden::make('seen')->default([]),
                        TextEntry::make('affected')
                            ->hiddenLabel()
                            ->state(fn (Get $get) => self::affectedList(self::state($get)))
                            ->html(),
                        Radio::make('decision')
                            ->label('What happens to them?')
                            ->options([
                                AffectedBookings::Cancel->value => 'Cancel them and tell the clients',
                                AffectedBookings::Keep->value => 'Keep them; they are listed under "Needs attention" until you sort them out',
                            ])
                            ->visible(fn (Get $get) => is_array($get('seen')) && $get('seen') !== [])
                            ->required(),
                    ]),
            ]);
    }

    /**
     * The period in the form as UTC instants: whole days from local midnight to the midnight after the last day.
     * Null while incomplete. A time that does not exist when the clocks go forward is refused (or null, quietly).
     *
     * @param  array<string, mixed>  $data
     * @return array{?Specialist, CarbonImmutable, CarbonImmutable}|null
     *
     * @throws BookingRefused
     */
    public static function period(array $data, bool $quiet = false): ?array
    {
        $specialist = self::specialist($data['specialist_id'] ?? null);
        $availability = app(Availability::class);

        try {
            $first = self::date($data['from_date'] ?? null);

            if ($data['whole_days'] ?? true) {
                $last = self::date($data['until_date'] ?? null);

                if ($first === null || $last === null || $last < $first) {
                    return null;
                }

                return [$specialist, $availability->instant($first, 0, 0), $availability->instant($last->addDay(), 0, 0)];
            }

            $fromTime = self::clock($data['from_time'] ?? null);
            $untilTime = self::clock($data['until_time'] ?? null);

            if ($first === null || $fromTime === null || $untilTime === null || $untilTime <= $fromTime) {
                return null;
            }

            return [$specialist, $availability->instant($first, ...$fromTime), $availability->instant($first, ...$untilTime)];
        } catch (BookingRefused $e) {
            if ($quiet) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @return list<int>
     */
    public static function affectedIds(?Specialist $specialist, ?CarbonImmutable $from, ?CarbonImmutable $until): array
    {
        if ($from === null || $until === null) {
            return [];
        }

        return array_values(app(TimeOffs::class)->affected($specialist, $from, $until)->modelKeys());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function affectedList(array $data): HtmlString
    {
        try {
            $period = self::period($data);
        } catch (BookingRefused $e) {
            return new HtmlString(e($e->refusal->description()));
        }

        if ($period === null) {
            return new HtmlString('Choose the days to see the bookings in them.');
        }

        $bookings = app(TimeOffs::class)->affected(...$period)->load('client', 'specialist');

        if ($bookings->isEmpty()) {
            return new HtmlString('No upcoming bookings in this time.');
        }

        $items = $bookings->map(fn (Booking $booking) => '<li>'.e(implode(' · ', array_filter([
            StudioTime::format($booking->starts_at),
            $booking->service_name,
            $booking->specialist->name,
            $booking->client->name,
            ($problem = ClientReach::problem($booking->client)) === null ? null : $problem.($booking->client->phone !== null ? ', phone '.$booking->client->phone : ', no phone saved'),
        ]))).'</li>');

        $count = $bookings->count() === 1 ? '1 booking' : $bookings->count().' bookings';

        return new HtmlString('<p>'.$count.', '.e(StudioTime::label()).':</p><ul style="list-style: disc; padding-left: 1.25rem">'.$items->join('').'</ul>');
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(Get $get): array
    {
        return [
            'specialist_id' => $get('specialist_id'),
            'whole_days' => $get('whole_days'),
            'from_date' => $get('from_date'),
            'until_date' => $get('until_date'),
            'from_time' => $get('from_time'),
            'until_time' => $get('until_time'),
        ];
    }

    private static function specialist(mixed $id): ?Specialist
    {
        return is_numeric($id) ? Specialist::query()->whereKey((int) $id)->first() : null;
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), StudioSettings::current()->timezone) ?: null;
    }

    /**
     * @return array{int, int}|null
     */
    private static function clock(mixed $value): ?array
    {
        return is_string($value) && preg_match('/^(\d{2}):(\d{2})$/', $value, $match) === 1 ? [(int) $match[1], (int) $match[2]] : null;
    }

    /**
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
}
