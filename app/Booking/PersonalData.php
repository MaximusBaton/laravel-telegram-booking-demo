<?php

namespace App\Booking;

use App\Enums\Actor;
use App\Enums\BookingSource;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\TelegramUpdate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Delete personal data": upcoming bookings are cancelled and their times freed, then the name,
 * Telegram ID, username, phone and saved Telegram updates of the client are erased. Past bookings stay,
 * without the person.
 */
final class PersonalData
{
    public const ERASED_NAME = 'Deleted client';

    public function __construct(private readonly Bookings $bookings) {}

    public function upcomingBookings(Client $client): int
    {
        return Booking::query()->upcoming()->where('client_id', $client->id)->count();
    }

    /**
     * Returns how many upcoming bookings were cancelled.
     */
    public function erase(Client $client, User $admin): int
    {
        return DB::transaction(function () use ($client, $admin) {
            $client = Client::query()->lockForUpdate()->findOrFail($client->id);
            $cancelled = 0;

            // The client is not told: the bot is about to forget who they are.
            foreach (Booking::query()->upcoming()->where('client_id', $client->id)->get() as $booking) {
                $this->bookings->cancel($booking, BookingSource::Admin, $admin);
                $cancelled++;
            }

            if ($client->telegram_id !== null) {
                TelegramUpdate::query()->where('from_id', $client->telegram_id)->delete();
            }

            $client->update([
                'name' => self::ERASED_NAME,
                'telegram_id' => null,
                'username' => null,
                'phone' => null,
                'can_message' => false,
                'erased_at' => CarbonImmutable::now(),
            ]);

            EventLog::record(EventType::PersonalDataErased, Actor::Admin, client: $client, data: ['cancelled_bookings' => $cancelled], user: $admin);

            return $cancelled;
        });
    }
}
