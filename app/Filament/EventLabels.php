<?php

namespace App\Filament;

use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\EventType;
use App\Enums\ReminderKind;
use App\Models\EventLog;
use App\Models\Specialist;
use Carbon\CarbonImmutable;

/**
 * The event log in plain words. Its times are UTC, as stored.
 */
final class EventLabels
{
    public static function type(EventType $type): string
    {
        return match ($type) {
            EventType::BookingCreated => 'Booked',
            EventType::BookingRescheduled => 'Moved',
            EventType::BookingCancelled => 'Cancelled',
            EventType::TimeOffCreated => 'Time off added',
            EventType::BookingKeptOnClosedDay => 'Kept on a closed day',
            EventType::ClientConfirmed => 'Client confirmed they will come',
            EventType::ReminderSent => 'Reminder sent',
            EventType::MessageUndeliverable => 'Message not delivered',
            EventType::BookingCompleted => 'Marked as completed',
            EventType::BookingNoShow => 'Marked as no-show',
            EventType::AttentionReviewed => 'Marked as reviewed',
            EventType::PersonalDataErased => 'Personal data deleted',
            EventType::TimeOffRemoved => 'Time off removed',
        };
    }

    public static function by(EventLog $event): string
    {
        return match ($event->actor) {
            Actor::Client => 'by the client',
            Actor::Admin => 'by '.($event->user->name ?? 'an admin'),
            Actor::System => 'automatically',
        };
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function details(?array $data): ?string
    {
        if ($data === null || $data === []) {
            return null;
        }

        $parts = [];

        foreach ($data as $key => $value) {
            $text = match ($key) {
                'starts_at' => 'Time: '.self::utc($value),
                'from' => 'From: '.self::utc($value),
                'to' => 'To: '.self::utc($value),
                'until' => 'Until: '.self::utc($value),
                'specialist_id' => array_key_exists('time_off_id', $data) && $value === null
                    ? 'Whole studio'
                    : 'Specialist: '.(Specialist::query()->whereKey($value)->value('name') ?? 'removed'),
                'bookings' => 'Bookings in that time: '.self::scalar($value),
                'decision' => $value === 'cancel' ? 'Cancelled them and told the clients' : 'Kept them',
                'kind' => is_string($value) && ReminderKind::tryFrom($value) === ReminderKind::DayBefore ? 'A day before' : 'Two hours before',
                'cancelled_bookings' => 'Upcoming bookings cancelled: '.self::scalar($value),
                'reason' => match (true) {
                    $value === 'time_off' => 'Because of time off',
                    is_string($value) && Attention::tryFrom($value) !== null => AttentionText::short(Attention::from($value)),
                    default => 'Telegram said: '.self::scalar($value),
                },
                // Internal references: the booking and time off are shown elsewhere.
                'service_id', 'time_off_id' => null,
                default => ucfirst(str_replace('_', ' ', (string) $key)).': '.self::scalar($value),
            };

            if ($text !== null) {
                $parts[] = $text;
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private static function utc(mixed $value): string
    {
        return is_string($value) ? CarbonImmutable::parse($value)->utc()->format('M j, Y H:i').' UTC' : self::scalar($value);
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }
}
