<?php

namespace App\Filament\Resources\Bookings\Schemas;

use App\Booking\Appointment;
use App\Booking\Availability;
use App\Enums\BookingSource;
use App\Filament\Resources\Bookings\BookingActions;
use App\Filament\StudioTime;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * A booking the studio makes, for example on a phone call. The times offered are the free ones; saving
 * checks again, by the same rules as the bot, without the rules meant only for clients (B14).
 */
class BookingForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('client_id')
                    ->label('Client')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(fn (string $search): array => Client::query()
                        ->whereNull('erased_at')
                        ->where(fn ($query) => $query
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('username', 'like', '%'.ltrim($search, '@').'%'))
                        ->orderBy('name')
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(fn (Client $client) => [$client->id => self::clientLabel($client)])
                        ->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ($client = Client::query()->whereKey($value)->first()) !== null ? self::clientLabel($client) : null)
                    ->createOptionForm([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('phone')->tel()->maxLength(32),
                    ])
                    ->createOptionUsing(fn (array $data): int => Client::query()->create([
                        'name' => $data['name'],
                        'phone' => $data['phone'] ?? null,
                        // No Telegram: the bot cannot write to them.
                        'can_message' => false,
                    ])->id)
                    ->helperText('Find a client by name or phone, or add a new one with the + button.')
                    ->columnSpanFull(),
                Select::make('service_id')
                    ->label('Service')
                    ->options(fn (): array => Service::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all())
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::keepPickedTime($get, $set)),
                Select::make('specialist_id')
                    ->label('Specialist')
                    ->options(fn (Get $get): array => self::specialists($get('service_id')))
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::keepPickedTime($get, $set)),
                DatePicker::make('date')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::keepPickedTime($get, $set)),
                Select::make('time')
                    ->label(fn (): string => 'Time ('.StudioTime::label().')')
                    ->options(fn (Get $get): array => self::freeTimes($get))
                    ->required()
                    ->helperText(fn (Get $get): ?string => self::timeHint($get)),
                // The time clicked on the schedule, kept while the service is chosen.
                Hidden::make('picked_time'),
            ]);
    }

    public static function clientLabel(Client $client): string
    {
        return $client->name.($client->phone !== null ? ' · '.$client->phone : '').($client->username !== null ? ' · @'.$client->username : '');
    }

    /**
     * Active specialists who do the service; all active ones until a service is chosen.
     *
     * @return array<int, string>
     */
    private static function specialists(mixed $serviceId): array
    {
        $service = is_numeric($serviceId) ? Service::query()->find((int) $serviceId) : null;
        $query = $service !== null ? Specialist::offering($service) : Specialist::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id');

        return $query->pluck('name', 'id')->all();
    }

    /**
     * @return array<string, string>
     */
    private static function freeTimes(Get $get): array
    {
        $service = is_numeric($get('service_id')) ? Service::query()->find((int) $get('service_id')) : null;
        $specialist = is_numeric($get('specialist_id')) ? Specialist::query()->find((int) $get('specialist_id')) : null;
        $date = $get('date');

        if ($service === null || $specialist === null || ! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return [];
        }

        $times = [];

        foreach (app(Availability::class)->slots(Appointment::of($service), $specialist, BookingActions::day($date), BookingSource::Admin) as $slot) {
            $time = StudioTime::time($slot->startsAt);
            $times[$time] = $time;
        }

        return $times;
    }

    private static function keepPickedTime(Get $get, Set $set): void
    {
        $picked = $get('picked_time');
        $set('time', is_string($picked) && array_key_exists($picked, self::freeTimes($get)) ? $picked : null);
    }

    private static function timeHint(Get $get): ?string
    {
        if (blank($get('service_id')) || blank($get('specialist_id')) || blank($get('date'))) {
            return 'Choose the service, specialist and day to see the free times.';
        }

        $free = self::freeTimes($get);
        $picked = $get('picked_time');

        if ($free === []) {
            return 'No free time on this day for this service with this specialist.';
        }

        if (is_string($picked) && ! array_key_exists($picked, $free)) {
            return "{$picked} is not free for this service: it is taken, or the service does not fit before a break or the end of the day.";
        }

        return null;
    }
}
