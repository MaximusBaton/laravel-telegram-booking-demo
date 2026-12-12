<?php

namespace App\Filament\Pages;

use App\Booking\ScheduleChecks;
use App\Models\Specialist;
use App\Models\StudioSettings;
use BackedEnum;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The studio and its booking rules.
 *
 * @property-read Schema $form
 */
class StudioSettingsPage extends Page
{
    private const NOTICE = [
        0 => 'No limit',
        30 => '30 minutes',
        60 => '1 hour',
        120 => '2 hours',
        180 => '3 hours',
        240 => '4 hours',
        360 => '6 hours',
        720 => '12 hours',
        1440 => '1 day',
        2880 => '2 days',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'Studio settings';

    protected static ?string $title = 'Studio settings';

    protected static ?string $slug = 'settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(StudioSettings::current()->attributesToArray());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Studio')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Studio name')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('address')
                            ->helperText('The bot shows it with every booking.')
                            ->required()
                            ->maxLength(255),
                        Select::make('timezone')
                            ->label('Time zone')
                            ->options(fn () => array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()))
                            ->searchable()
                            ->required()
                            ->helperText('Working hours and every time in the bot and here are in this time zone.'),
                        Select::make('currency')
                            ->options(['EUR' => 'Euro (€)', 'USD' => 'US dollar ($)', 'GBP' => 'Pound sterling (£)'])
                            ->required(),
                    ]),
                Section::make('Booking rules for clients')
                    ->description('They apply in the bot. The studio can book any free time here.')
                    ->columns(2)
                    ->schema([
                        Select::make('min_notice_minutes')
                            ->label('Book at least this long in advance')
                            ->options(self::NOTICE)
                            ->required(),
                        TextInput::make('max_days_ahead')
                            ->label('Book at most this many days ahead')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->required(),
                        Select::make('bot_slot_step_minutes')
                            ->label('Times offered in the bot')
                            ->options([15 => 'Every 15 minutes', 30 => 'Every 30 minutes', 60 => 'Every hour'])
                            ->required(),
                        TextInput::make('max_future_bookings')
                            ->label('Upcoming bookings per client')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(20)
                            ->required(),
                        Select::make('change_deadline_minutes')
                            ->label('Clients can move or cancel until')
                            ->options(collect(self::NOTICE)->map(fn (string $label, int $minutes) => $minutes === 0 ? 'The start of the visit' : $label.' before')->all())
                            ->required(),
                    ]),
                Section::make('Notifications')
                    ->schema([
                        TextInput::make('notification_chat_id')
                            ->label('Studio chat in Telegram')
                            ->integer()
                            ->placeholder('-1001234567890')
                            ->helperText('The bot tells this chat about new bookings, changes and cancellations. Add the bot to your group and enter the group\'s number here. Empty: no messages to the studio.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')->label('Save')->submit('save'),
                        ]),
                    ]),
            ]);
    }

    public function save(): void
    {
        $settings = StudioSettings::current();
        $timezone = $settings->timezone;

        $settings->update($this->form->getState());

        Notification::make()->success()->title('Settings saved')->send();

        if ($settings->timezone === $timezone) {
            return;
        }

        // Bookings keep their moment; the working hours now mean other moments.
        $marked = Specialist::query()->get()->sum(fn (Specialist $specialist) => app(ScheduleChecks::class)->recheck($specialist));

        if ($marked > 0) {
            Notification::make()
                ->warning()
                ->title($marked === 1 ? '1 upcoming booking needs attention' : "{$marked} upcoming bookings need attention")
                ->body('With the new time zone they are outside working hours. They stay booked; you find them on top of the Schedule.')
                ->persistent()
                ->send();
        }
    }
}
