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
    case BookingCompleted = 'booking_completed';
    case BookingNoShow = 'booking_no_show';
    case AttentionReviewed = 'attention_reviewed';
    case PersonalDataErased = 'personal_data_erased';
    case TimeOffRemoved = 'time_off_removed';
}
