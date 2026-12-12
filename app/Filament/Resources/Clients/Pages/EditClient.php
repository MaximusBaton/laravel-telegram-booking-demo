<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Booking\PersonalData;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('bookings')
                ->label('Bookings')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->color('gray')
                ->url(fn (Client $record): string => self::bookingsUrl($record)),
            self::eraseAction(),
        ];
    }

    /**
     * All the client's bookings, past and upcoming.
     */
    public static function bookingsUrl(Client $client): string
    {
        return BookingResource::getUrl('index', ['filters' => ['client' => ['value' => $client->id], 'period' => ['value' => 'all']]]);
    }

    public static function eraseAction(): Action
    {
        return Action::make('erase')
            ->label('Delete personal data')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->visible(fn (Client $record): bool => $record->erased_at === null)
            ->requiresConfirmation()
            ->modalHeading(fn (Client $record): string => 'Delete the personal data of '.$record->name.'?')
            ->modalDescription(function (Client $record): string {
                $upcoming = app(PersonalData::class)->upcomingBookings($record);
                $text = 'The name, phone number, Telegram account and saved messages are deleted. Past visits stay in the statistics as "'.PersonalData::ERASED_NAME.'". This cannot be undone.';

                return match ($upcoming) {
                    0 => $text,
                    1 => 'This client has 1 upcoming booking. It will be cancelled and the time becomes free; the bot will not tell the client. '.$text,
                    default => "This client has {$upcoming} upcoming bookings. They will be cancelled and the time becomes free; the bot will not tell the client. {$text}",
                };
            })
            ->modalSubmitActionLabel('Delete personal data')
            ->action(function (Client $record): void {
                $cancelled = app(PersonalData::class)->erase($record, CurrentAdmin::get());

                Notification::make()
                    ->success()
                    ->title('Personal data deleted')
                    ->body(match ($cancelled) {
                        0 => null,
                        1 => '1 upcoming booking was cancelled.',
                        default => "{$cancelled} upcoming bookings were cancelled.",
                    })
                    ->send();
            })
            ->successRedirectUrl(ClientResource::getUrl('index'));
    }

    protected function getRedirectUrl(): string
    {
        return ClientResource::getUrl('index');
    }
}
