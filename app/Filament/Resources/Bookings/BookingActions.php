<?php

namespace App\Filament\Resources\Bookings;

use App\Booking\Appointment;
use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Bot\Notifications;
use App\Enums\Actor;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Filament\ClientReach;
use App\Filament\CurrentAdmin;
use App\Filament\StudioTime;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;

/**
 * What the admin can do with a booking: the same rules as the bot apply where they matter (B14).
 */
final class BookingActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::reschedule(), self::cancel(), self::completed(), self::noShow(), self::reviewed()];
    }

    public static function reschedule(): Action
    {
        return Action::make('reschedule')
            ->label('Move')
            ->icon('heroicon-o-arrow-right-circle')
            ->visible(fn (Booking $record): bool => self::upcoming($record))
            ->modalHeading('Move the booking')
            ->modalDescription(fn (Booking $record): string => 'Same service and specialist, another time. '.StudioTime::note().' '.self::whoIsTold($record))
            ->fillForm(fn (Booking $record): array => ['date' => StudioTime::local($record->starts_at)->format('Y-m-d')])
            ->schema([
                DatePicker::make('date')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('time', null)),
                Select::make('time')
                    ->label(fn (): string => 'Time ('.StudioTime::label().')')
                    ->options(fn (Get $get, Booking $record): array => self::freeTimes($record, $get('date')))
                    ->required()
                    ->helperText(fn (Get $get, Booking $record): ?string => filled($get('date')) && self::freeTimes($record, $get('date')) === [] ? 'No free time on this day for this visit.' : null),
            ])
            ->action(function (Booking $record, array $data, Action $action, Bookings $bookings, Availability $availability, Notifications $notifications): void {
                $from = $record->starts_at;

                try {
                    $startsAt = $availability->instant(self::day((string) $data['date']), ...self::clock((string) $data['time']));
                    $moved = $bookings->reschedule($record, $startsAt, BookingSource::Admin, CurrentAdmin::get());
                } catch (BookingRefused $e) {
                    Notification::make()->danger()->title('The booking was not moved')->body($e->refusal->description())->send();
                    $action->halt();

                    return;
                }

                if ($moved->wasChanged('starts_at')) {
                    $notifications->movedByStudio($moved->load('client', 'specialist'), $from);
                }

                $record->refresh();
                Notification::make()->success()->title('Booking moved')->body(e(self::whoIsTold($record)))->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label('Cancel booking')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (Booking $record): bool => self::upcoming($record))
            ->requiresConfirmation()
            ->modalHeading('Cancel this booking?')
            ->modalDescription(fn (Booking $record): string => 'The time becomes free for others. '.self::whoIsTold($record))
            ->modalSubmitActionLabel('Cancel booking')
            ->modalCancelActionLabel('Keep it')
            ->action(function (Booking $record, Bookings $bookings, Notifications $notifications): void {
                try {
                    $cancelled = $bookings->cancel($record, BookingSource::Admin, CurrentAdmin::get());
                } catch (BookingRefused $e) {
                    Notification::make()->danger()->title('The booking was not cancelled')->body($e->refusal->description())->send();

                    return;
                }

                if ($cancelled->wasChanged('status')) {
                    $notifications->cancelledByStudio($cancelled->load('client', 'specialist'));
                }

                $record->refresh();
                Notification::make()->success()->title('Booking cancelled')->body(e(self::whoIsTold($record)))->send();
            });
    }

    public static function completed(): Action
    {
        return self::attendance('completed', 'Mark as completed', 'heroicon-o-check-circle', BookingStatus::Completed);
    }

    public static function noShow(): Action
    {
        return self::attendance('noShow', 'Mark as no-show', 'heroicon-o-user-minus', BookingStatus::NoShow);
    }

    public static function reviewed(): Action
    {
        return Action::make('reviewed')
            ->label('Mark as reviewed')
            ->icon('heroicon-o-eye')
            ->visible(fn (Booking $record): bool => $record->attention !== null)
            ->action(function (Booking $record): void {
                $was = $record->attention;
                $record->update(['attention' => null]);
                EventLog::record(EventType::AttentionReviewed, Actor::Admin, $record, data: ['reason' => $was?->value], user: CurrentAdmin::get());
                Notification::make()->success()->title('Marked as reviewed')->send();
            });
    }

    private static function attendance(string $name, string $label, string $icon, BookingStatus $status): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color('gray')
            // After the visit has started; one can be corrected to the other.
            ->visible(fn (Booking $record): bool => $record->status !== BookingStatus::Cancelled && $record->status !== $status && $record->starts_at <= CarbonImmutable::now())
            ->action(function (Booking $record, Bookings $bookings) use ($status, $label): void {
                try {
                    $bookings->markAttendance($record, $status, CurrentAdmin::get());
                } catch (BookingRefused $e) {
                    Notification::make()->danger()->title('Not saved')->body($e->refusal->description())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title(str_replace('Mark as', 'Marked as', $label))->send();
            });
    }

    /**
     * Free start times for moving the booking on a local day, its own time left out.
     *
     * @return array<string, string>
     */
    private static function freeTimes(Booking $booking, mixed $date): array
    {
        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return [];
        }

        $times = [];

        foreach (app(Availability::class)->slots(Appointment::moving($booking), $booking->specialist, self::day($date), BookingSource::Admin) as $slot) {
            if (! $slot->startsAt->equalTo($booking->starts_at)) {
                $time = StudioTime::time($slot->startsAt);
                $times[$time] = $time;
            }
        }

        return $times;
    }

    public static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, StudioSettings::current()->timezone) ?? throw new InvalidArgumentException("Not a date: {$date}");
    }

    /**
     * @return array{int, int}
     */
    public static function clock(string $time): array
    {
        [$hour, $minute] = explode(':', $time) + [1 => '0'];

        return [(int) $hour, (int) $minute];
    }

    private static function upcoming(Booking $booking): bool
    {
        return $booking->status === BookingStatus::Confirmed && $booking->starts_at > CarbonImmutable::now();
    }

    /**
     * Whether the bot tells the client, or the studio has to.
     */
    public static function whoIsTold(Booking $booking): string
    {
        $problem = ClientReach::sentence($booking->client);

        return $problem === null
            ? 'The bot tells the client.'
            : $problem.' '.($booking->client->phone !== null ? 'Call them at '.$booking->client->phone.'.' : 'Tell them yourself.');
    }
}
