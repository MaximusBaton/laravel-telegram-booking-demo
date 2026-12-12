<?php

namespace App\Booking;

/**
 * Why a time cannot be booked or a booking cannot be changed.
 */
enum Refusal: string
{
    // Rules for clients in the bot.
    case TooSoon = 'too_soon';
    case TooFar = 'too_far';
    case LimitReached = 'limit_reached';
    case TooLateToChange = 'too_late_to_change';
    // Rules for everyone.
    case InPast = 'in_past';
    case OffGrid = 'off_grid';
    case NoSuchTime = 'no_such_time';
    case OutsideHours = 'outside_hours';
    case Closed = 'closed';
    case Taken = 'taken';
    case SpecialistUnavailable = 'specialist_unavailable';
    case ServiceUnavailable = 'service_unavailable';
    case NotChangeable = 'not_changeable';
    case NotStarted = 'not_started';

    /**
     * Plain words for the admin panel and the event log.
     */
    public function description(): string
    {
        return match ($this) {
            self::TooSoon => 'Too soon: clients book at least the minimum notice ahead.',
            self::TooFar => 'Too far ahead for clients to book.',
            self::LimitReached => 'The client already has the maximum number of upcoming bookings.',
            self::TooLateToChange => 'Too close to the start to change it in the bot.',
            self::InPast => 'This time has already passed.',
            self::OffGrid => 'The time does not fall on the booking grid.',
            self::NoSuchTime => 'This time does not exist on that day: the clocks go forward an hour at 2:00.',
            self::OutsideHours => 'Outside the specialist\'s working hours, or the service does not fit before a break or the end of the day.',
            self::Closed => 'The specialist or the studio is off at this time.',
            self::Taken => 'The specialist already has a booking at this time.',
            self::SpecialistUnavailable => 'The specialist is not active or does not do this service.',
            self::ServiceUnavailable => 'The service is not offered at the moment.',
            self::NotChangeable => 'Only upcoming confirmed bookings can be changed.',
            self::NotStarted => 'The visit has not started yet.',
        };
    }
}
