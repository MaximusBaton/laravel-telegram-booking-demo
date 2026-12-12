<?php

namespace App\Simulator;

use App\Models\Booking;
use App\Models\BookingReminder;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\FakeBotCall;
use App\Models\SimulatedUpdate;
use App\Models\StudioSettings;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\DB;

/**
 * Anna, Alex and Maria start over: their bookings, chats and the studio chat are cleared. Nothing else is touched.
 */
final class SimulatorReset
{
    public function run(): void
    {
        $telegramIds = Personas::ids();
        $chatIds = $telegramIds;
        $studioChat = StudioSettings::current()->notification_chat_id;

        if ($studioChat !== null) {
            $chatIds[] = $studioChat;
        }

        DB::transaction(function () use ($telegramIds, $chatIds) {
            $clientIds = Client::query()->whereIn('telegram_id', $telegramIds)->pluck('id');
            $bookingIds = Booking::query()->whereIn('client_id', $clientIds)->pluck('id');

            // The bot's side.
            EventLog::query()->whereIn('client_id', $clientIds)->orWhereIn('booking_id', $bookingIds)->delete();
            BookingReminder::query()->whereIn('booking_id', $bookingIds)->delete();
            Booking::query()->whereIn('id', $bookingIds)->delete();
            Client::query()->whereIn('id', $clientIds)->delete();
            TelegramUpdate::query()->whereIn('from_id', $telegramIds)->delete();

            // Telegram's side.
            $callbackIds = SimulatedUpdate::query()
                ->whereIn('user_id', $telegramIds)
                ->where('type', 'callback_query')
                ->pluck('id')
                ->map(fn (int $id) => SimulatedTelegram::callbackId($id))
                ->all();

            FakeBotCall::query()->whereIn('params->chat_id', $chatIds)->delete();
            FakeBotCall::query()->where('method', 'answerCallbackQuery')->whereIn('params->callback_query_id', $callbackIds)->delete();
            SimulatedUpdate::query()->whereIn('user_id', $telegramIds)->delete();
        });
    }
}
