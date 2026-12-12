<?php

namespace App\Enums;

enum ReminderKind: string
{
    case DayBefore = 'day_before';
    case TwoHours = 'two_hours';

    /**
     * How long before the start it is sent.
     */
    public function minutesBefore(): int
    {
        return match ($this) {
            self::DayBefore => 24 * 60,
            self::TwoHours => 2 * 60,
        };
    }

    /**
     * After this many minutes before the start it is too late to send: the day-before reminder is not
     * sent once the two-hour one is due.
     */
    public function lastMinutesBefore(): int
    {
        return match ($this) {
            self::DayBefore => self::TwoHours->minutesBefore(),
            self::TwoHours => 0,
        };
    }
}
