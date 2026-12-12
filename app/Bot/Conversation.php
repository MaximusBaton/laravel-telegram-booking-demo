<?php

namespace App\Bot;

use App\Booking\Appointment;
use App\Booking\Availability;
use App\Booking\BookingRefused;
use App\Booking\Bookings;
use App\Booking\Refusal;
use App\Enums\Actor;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use Carbon\CarbonImmutable;

/**
 * The bot's side of a private chat. A booking is made with buttons in one message that the bot edits
 * step by step. Everything a button carries is checked again here (B04).
 */
final class Conversation
{
    /**
     * Steps of making a booking: once their message has produced a booking, its buttons only show that booking.
     */
    private const BOOKING_STEPS = ['s', 'p', 'd', 't', 'c'];

    public function __construct(
        private readonly BotApi $bot,
        private readonly Screens $screens,
        private readonly Availability $availability,
        private readonly Bookings $bookings,
        private readonly Notifications $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $message
     */
    public function onMessage(array $message): void
    {
        $client = $this->client($message['from'] ?? null);

        if ($client === null || $client->telegram_id === null) {
            return;
        }

        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        $command = strtolower((string) preg_replace('~@\S+$~', '', strtok($text, ' ') ?: ''));

        $screen = match ($command) {
            '/start', '/help' => $this->screens->menu(),
            '/bookings' => $this->screens->bookings($client),
            '/book' => $this->screens->services(),
            default => $this->screens->menu('Please use the buttons below. Send /bookings to see your bookings.'),
        };

        $this->show($client->telegram_id, null, $screen);
    }

    /**
     * @param  array<string, mixed>  $callback
     */
    public function onCallback(array $callback): void
    {
        $id = (string) ($callback['id'] ?? '');
        $client = $this->client($callback['from'] ?? null);

        if ($client === null || $client->telegram_id === null) {
            $this->answer($id, null, false);

            return;
        }

        // A private chat's ID is the user's ID. The chat in the update is not trusted.
        $chatId = $client->telegram_id;
        $messageId = data_get($callback, 'message.message_id');
        $messageId = is_int($messageId) ? $messageId : null;
        $data = is_string($callback['data'] ?? null) ? $callback['data'] : '';

        $screen = $this->route($client, $chatId, $messageId, $data);

        // Every press is answered, or the button keeps spinning.
        $this->answer($id, $screen->notice, $screen->alert);
        $this->show($chatId, $screen->asNewMessage ? null : $messageId, $screen);
    }

    private function route(Client $client, int $chatId, ?int $messageId, string $data): Screen
    {
        $parts = explode(':', $data);
        $action = array_shift($parts);
        $requestKey = $messageId === null ? null : "tg:{$chatId}:{$messageId}";

        // This message already made a booking: its old buttons cannot make another one.
        if ($requestKey !== null && ($action === 'b' || in_array($action, self::BOOKING_STEPS, true))) {
            $done = Booking::query()->where('request_key', $requestKey)->with('specialist')->first();

            if ($done !== null) {
                return match (true) {
                    $action === 'b' => $this->screens->services()->asNew(),
                    $done->status === BookingStatus::Confirmed => $this->screens->confirmed($done)->withNotice('This booking is already confirmed.'),
                    default => $this->screens->bookings($client)->withNotice('This message is out of date.'),
                };
            }
        }

        return match ($action) {
            'm' => $this->screens->menu(),
            'b' => $this->screens->services(),
            'B' => $this->screens->services()->asNew(),
            's' => $this->withService($parts, 1, fn (Service $service) => $this->screens->specialists($service)),
            'p' => $this->withSpecialist($parts, 2, 3, fn (Service $service, ?Specialist $specialist) => $this->screens->days($service, $specialist, self::date($parts[2] ?? null))),
            'd' => $this->withSpecialist($parts, 3, 4, fn (Service $service, ?Specialist $specialist) => $this->day($service, $specialist, self::date($parts[2] ?? null), self::page($parts[3] ?? null))),
            't' => $this->withSpecialist($parts, 3, 3, fn (Service $service, ?Specialist $specialist) => $this->review($service, $specialist, self::instant($parts[2] ?? null))),
            'c' => $this->withSpecialist($parts, 3, 3, fn (Service $service, ?Specialist $specialist) => $this->confirm($client, $service, $specialist, self::instant($parts[2] ?? null), $requestKey)),
            'l' => $this->screens->bookings($client),
            'x' => $this->withBooking($client, $parts, 1, 1, fn (Booking $booking) => $this->cancelAsk($booking)),
            'xy' => $this->withBooking($client, $parts, 1, 1, fn (Booking $booking) => $this->cancel($booking)),
            'ok' => $this->withBooking($client, $parts, 1, 1, fn (Booking $booking) => $this->confirmAttendance($booking)),
            'r' => $this->withBooking($client, $parts, 1, 2, fn (Booking $booking) => $this->changeable($booking) ?? $this->screens->rescheduleDays($booking, self::date($parts[1] ?? null))),
            'rd' => $this->withBooking($client, $parts, 2, 3, fn (Booking $booking) => $this->rescheduleDay($booking, self::date($parts[1] ?? null), self::page($parts[2] ?? null))),
            'rt' => $this->withBooking($client, $parts, 2, 2, fn (Booking $booking) => $this->rescheduleReview($booking, self::instant($parts[1] ?? null))),
            'rc' => $this->withBooking($client, $parts, 2, 2, fn (Booking $booking) => $this->reschedule($booking, self::instant($parts[1] ?? null))),
            default => $this->outdated(),
        };
    }

    // Booking.

    private function day(Service $service, ?Specialist $specialist, ?CarbonImmutable $day, ?int $page): Screen
    {
        return $day === null || $page === null ? $this->outdated() : $this->screens->times($service, $specialist, $day, page: $page);
    }

    private function review(Service $service, ?Specialist $specialist, ?CarbonImmutable $startsAt): Screen
    {
        if ($startsAt === null) {
            return $this->outdated();
        }

        $refusal = $this->availability->checkAnyone(Appointment::of($service), $specialist, $startsAt, BookingSource::Bot);

        return $refusal === null
            ? $this->screens->review($service, $specialist, $startsAt)
            : $this->refused($refusal, $service, $specialist, $startsAt);
    }

    private function confirm(Client $client, Service $service, ?Specialist $specialist, ?CarbonImmutable $startsAt, ?string $requestKey): Screen
    {
        if ($startsAt === null) {
            return $this->outdated();
        }

        try {
            $booking = $this->bookings->book($client, $service, $specialist, $startsAt, BookingSource::Bot, $requestKey);
        } catch (BookingRefused $e) {
            return $this->refused($e->refusal, $service, $specialist, $startsAt, $e);
        }

        $booking->load('specialist', 'client');

        // Pressed twice, or Telegram sent the press again: one booking and one message to the studio (B03).
        if (! $booking->wasRecentlyCreated) {
            return $this->screens->confirmed($booking)->withNotice('This booking is already confirmed.');
        }

        $this->notifications->studio(Texts::studioNew($booking));

        return $this->screens->confirmed($booking)->withNotice('Booked!');
    }

    private function refused(Refusal $refusal, Service $service, ?Specialist $specialist, CarbonImmutable $startsAt, ?BookingRefused $exception = null): Screen
    {
        $day = $this->availability->localDay($startsAt->setTimezone(StudioSettings::current()->timezone));

        return match ($refusal) {
            Refusal::Taken, Refusal::Closed => $this->screens
                ->taken($service, $specialist, $startsAt, $exception !== null ? $exception->alternative : $this->availability->nearest(Appointment::of($service), $specialist, $startsAt, BookingSource::Bot), $refusal === Refusal::Closed)
                ->withNotice('Sorry, this time is no longer free.'),
            Refusal::LimitReached => $this->screens->limitReached(),
            Refusal::ServiceUnavailable => $this->screens->services()->withNotice('That service is no longer offered.'),
            Refusal::SpecialistUnavailable => $this->screens->specialists($service)->withNotice('That specialist is not available. Please choose again.'),
            // Too soon now, in the past, or not on offer: a fresh list for that day (B02), or of days.
            default => ($day < $this->availability->today() || $refusal === Refusal::TooFar
                ? $this->screens->days($service, $specialist)
                : $this->screens->times($service, $specialist, $day, 'That time is no longer available. Here are the free times:'))
                ->withNotice('That time is no longer available.'),
        };
    }

    // The client's bookings.

    private function cancelAsk(Booking $booking): Screen
    {
        return $this->changeable($booking) ?? $this->screens->cancelAsk($booking);
    }

    private function cancel(Booking $booking): Screen
    {
        try {
            $booking = $this->bookings->cancel($booking, BookingSource::Bot);
        } catch (BookingRefused $e) {
            return $this->changeRefused($e->refusal);
        }

        $booking->load('specialist', 'client');

        // Pressed twice: cancelled once, one message to the studio (B03).
        if ($booking->wasChanged('status')) {
            $this->notifications->studio(Texts::studioCancelled($booking));
        }

        return $this->screens->cancelled($booking)->withNotice('Cancelled.');
    }

    private function confirmAttendance(Booking $booking): Screen
    {
        if ($booking->status !== BookingStatus::Confirmed || $booking->starts_at <= CarbonImmutable::now()) {
            return $this->screens->bookings($booking->client)->withNotice('This booking is no longer active.');
        }

        if ($booking->client_confirmed_at === null) {
            $booking->update(['client_confirmed_at' => CarbonImmutable::now()]);
            EventLog::record(EventType::ClientConfirmed, Actor::Client, $booking);
        }

        return $this->screens->attendanceConfirmed($booking)->withNotice('Thanks! See you then.');
    }

    private function rescheduleDay(Booking $booking, ?CarbonImmutable $day, ?int $page): Screen
    {
        if ($day === null || $page === null) {
            return $this->outdated();
        }

        return $this->changeable($booking) ?? $this->screens->rescheduleTimes($booking, $day, page: $page);
    }

    private function rescheduleReview(Booking $booking, ?CarbonImmutable $startsAt): Screen
    {
        if ($startsAt === null) {
            return $this->outdated();
        }

        $refusal = $this->changeable($booking);

        if ($refusal !== null) {
            return $refusal;
        }

        $check = $this->availability->check($booking->specialist, Appointment::moving($booking), $startsAt, BookingSource::Bot);

        return $check === null
            ? $this->screens->rescheduleReview($booking, $startsAt)
            : $this->rescheduleRefused($booking, $check, $startsAt);
    }

    private function reschedule(Booking $booking, ?CarbonImmutable $startsAt): Screen
    {
        if ($startsAt === null) {
            return $this->outdated();
        }

        $from = $booking->starts_at;

        try {
            $booking = $this->bookings->reschedule($booking, $startsAt, BookingSource::Bot);
        } catch (BookingRefused $e) {
            return in_array($e->refusal, [Refusal::TooLateToChange, Refusal::NotChangeable], true)
                ? $this->changeRefused($e->refusal)
                : $this->rescheduleRefused($booking, $e->refusal, $startsAt, $e);
        }

        $booking->load('specialist', 'client');

        // Pressed twice: moved once, one message to the studio (B03).
        if ($booking->wasChanged('starts_at')) {
            $this->notifications->studio(Texts::studioMoved($booking, $from));
        }

        return $this->screens->moved($booking)->withNotice('Moved.');
    }

    private function rescheduleRefused(Booking $booking, Refusal $refusal, CarbonImmutable $startsAt, ?BookingRefused $exception = null): Screen
    {
        if (in_array($refusal, [Refusal::Taken, Refusal::Closed], true)) {
            $nearest = $exception !== null ? $exception->alternative : $this->availability->nearest(Appointment::moving($booking), $booking->specialist, $startsAt, BookingSource::Bot);

            return $this->screens->rescheduleTaken($booking, $startsAt, $nearest)->withNotice('Sorry, this time is no longer free.');
        }

        $day = $this->availability->localDay($startsAt->setTimezone(StudioSettings::current()->timezone));

        if ($day < $this->availability->today() || $refusal === Refusal::TooFar) {
            return $this->screens->rescheduleDays($booking)->withNotice('That time is no longer available.');
        }

        return $this->screens->rescheduleTimes($booking, $day, 'That time is no longer available. Here are the free times:')
            ->withNotice('That time is no longer available.');
    }

    /**
     * Null if the client may still change the booking in the bot; otherwise what to show instead.
     */
    private function changeable(Booking $booking): ?Screen
    {
        $now = CarbonImmutable::now();

        if ($booking->status !== BookingStatus::Confirmed || $booking->starts_at <= $now) {
            return $this->changeRefused(Refusal::NotChangeable);
        }

        if ($booking->starts_at < $now->addMinutes(StudioSettings::current()->change_deadline_minutes)) {
            return $this->changeRefused(Refusal::TooLateToChange);
        }

        return null;
    }

    private function changeRefused(Refusal $refusal): Screen
    {
        return $refusal === Refusal::TooLateToChange
            ? $this->screens->tooLateToChange()->withNotice('Too late to change it here.', alert: false)
            : $this->screens->menu('This booking can no longer be changed.')->withNotice('This booking can no longer be changed.');
    }

    // Checking what a button carries (B04).

    /**
     * @param  list<string>  $parts
     * @param  callable(Service): Screen  $next
     */
    private function withService(array $parts, int $count, callable $next): Screen
    {
        if (count($parts) !== $count || ! ctype_digit($parts[0])) {
            return $this->outdated();
        }

        $service = Service::query()->whereKey((int) $parts[0])->where('is_active', true)->first();

        return $service === null
            ? $this->screens->services()->withNotice('That service is no longer offered.')
            : $next($service);
    }

    /**
     * @param  list<string>  $parts
     * @param  callable(Service, ?Specialist): Screen  $next
     */
    private function withSpecialist(array $parts, int $min, int $max, callable $next): Screen
    {
        if (count($parts) < $min || count($parts) > $max || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1] ?? '')) {
            return $this->outdated();
        }

        return $this->withService([$parts[0]], 1, function (Service $service) use ($parts, $next) {
            $specialistId = (int) $parts[1];

            if ($specialistId === 0) {
                return $next($service, null);
            }

            // Active and doing this service, or not offered at all.
            $specialist = Specialist::offering($service)->whereKey($specialistId)->first();

            return $specialist === null
                ? $this->screens->specialists($service)->withNotice('That specialist is not available. Please choose again.')
                : $next($service, $specialist);
        });
    }

    /**
     * Only the client's own bookings: another client's booking is "not found", whatever its ID.
     *
     * @param  list<string>  $parts
     * @param  callable(Booking): Screen  $next
     */
    private function withBooking(Client $client, array $parts, int $min, int $max, callable $next): Screen
    {
        if (count($parts) < $min || count($parts) > $max || ! ctype_digit($parts[0])) {
            return $this->outdated();
        }

        $booking = Booking::query()->whereKey((int) $parts[0])->where('client_id', $client->id)->with('specialist', 'client')->first();

        return $booking === null
            ? $this->screens->bookings($client)->withNotice('That booking is not in your list.')
            : $next($booking);
    }

    private function outdated(): Screen
    {
        return $this->screens->menu()->withNotice('This button no longer works.');
    }

    /**
     * A local date from "20271214", or null if it is not one.
     */
    private static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^\d{8}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Ymd', $value, StudioSettings::current()->timezone);

        return $date !== null && $date->format('Ymd') === $value ? $date : null;
    }

    /**
     * A page of times: none given is the first one.
     */
    private static function page(?string $value): ?int
    {
        if ($value === null) {
            return 0;
        }

        return preg_match('/^\d{1,2}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * A UTC instant from a Unix time.
     */
    private static function instant(?string $value): ?CarbonImmutable
    {
        return $value !== null && preg_match('/^\d{9,11}$/', $value) === 1 ? CarbonImmutable::createFromTimestamp((int) $value, 'UTC') : null;
    }

    // Talking to Telegram.

    /**
     * The client, created or updated from the Telegram user. Writing to the bot means they can be messaged.
     */
    private function client(mixed $from): ?Client
    {
        if (! is_array($from) || ! is_int($from['id'] ?? null) || ($from['is_bot'] ?? false) === true) {
            return null;
        }

        $name = trim(((string) ($from['first_name'] ?? '')).' '.((string) ($from['last_name'] ?? '')));

        return Client::query()->updateOrCreate(['telegram_id' => $from['id']], [
            'name' => $name !== '' ? mb_substr($name, 0, 255) : 'Telegram user',
            'username' => is_string($from['username'] ?? null) ? $from['username'] : null,
            'can_message' => true,
        ]);
    }

    private function answer(string $callbackId, ?string $text, bool $alert): void
    {
        try {
            $this->bot->answerCallbackQuery($callbackId, $text, $alert);
        } catch (TelegramException) {
            // The press is too old to answer, or this is a retry and it was answered already.
        }
    }

    /**
     * Edits the message with the pressed button, or sends a new one when there is none to edit
     * (deleted, too old) or the screen asks for it.
     */
    private function show(int $chatId, ?int $messageId, Screen $screen): void
    {
        try {
            if ($messageId !== null) {
                try {
                    $this->bot->editMessageText($chatId, $messageId, $screen->html, $screen->keyboard->toMarkup());

                    return;
                } catch (TelegramException $e) {
                    // 400: the message is deleted or too old to edit. Anything else is not ours to handle here.
                    if ($e->errorCode !== 400) {
                        throw $e;
                    }
                }
            }

            $this->bot->sendMessage($chatId, $screen->html, $screen->keyboard->toMarkup());
        } catch (TelegramForbiddenException) {
            // The client blocked the bot.
            Client::query()->where('telegram_id', $chatId)->update(['can_message' => false]);
        }
    }
}
