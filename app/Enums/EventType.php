<?php

namespace App\Enums;

enum EventType: string
{
    case BookingCreated = 'booking_created';
    case BookingRescheduled = 'booking_rescheduled';
    case BookingCancelled = 'booking_cancelled';
    case TimeOffCreated = 'time_off_created';
    case BookingKeptOnClosedDay = 'booking_kept_on_closed_day';
    case ClientConfirmed = 'client_confirmed';
    case ReminderSent = 'reminder_sent';
    case MessageUndeliverable = 'message_undeliverable';
}
