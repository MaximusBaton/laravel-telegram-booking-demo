<?php

namespace App\Bot;

use App\Booking\Appointment;
use App\Booking\Availability;
use App\Booking\Slot;
use App\Enums\BookingSource;
use App\Enums\ReminderKind;
use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;

/**
 * What the bot shows at each step. Times come from Availability only.
 *
 * Button data, at most 64 bytes, checked again on the server when pressed (B04):
 *   m  menu            b  book (B: in a new message)   s:{service}   p:{service}:{specialist}[:{Ymd}]  days
 *   d:{service}:{specialist}:{Ymd}[:{page}]  times   t:{service}:{specialist}:{unix time}  review   c:...  confirm
 *   l  my bookings     x:{booking} / xy:{booking}  cancel   ok:{booking}  "I'll be there"
 *   r:{booking}[:{Ymd}] / rd:{booking}:{Ymd}[:{page}] / rt:{booking}:{unix time} / rc:...  reschedule
 * Specialist 0 is "Any specialist".
 */
final class Screens
{
    private const DAYS_PER_PAGE = 7;

    // Time buttons in one message; a longer day is shown in pages.
    public const TIMES_PER_PAGE = 20;

    public function __construct(private readonly Availability $availability) {}

    public function menu(?string $intro = null): Screen
    {
        $settings = StudioSettings::current();
        $html = $intro ?? '<b>'.Format::text($settings->name)."</b>\nBook a visit in a minute. You can move or cancel it here too.\n\nPrices are for reference: you pay at the studio.";

        return new Screen($html, Keyboard::make()->row(['Book' => 'b', 'My bookings' => 'l']));
    }

    public function services(): Screen
    {
        $services = Service::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();

        if ($services->isEmpty()) {
            return new Screen('Booking is not available at the moment. Please contact the studio.', Keyboard::make()->row(['‹ Back' => 'm']));
        }

        $keyboard = Keyboard::make();

        foreach ($services as $service) {
            $keyboard->row([self::serviceLine($service) => "s:{$service->id}"]);
        }

        return new Screen('What would you like to book?', $keyboard->row(['‹ Back' => 'm']));
    }

    public function specialists(Service $service): Screen
    {
        $specialists = Specialist::offering($service)->get();
        $html = '<b>'.Format::text($service->name).'</b> · '.Format::duration($service->duration_minutes).' · '.Format::price($service->price_cents);

        if ($specialists->isEmpty()) {
            return new Screen($html."\n\nNobody offers this at the moment.", Keyboard::make()->row(['Another service' => 'b']));
        }

        $names = [];

        foreach ($specialists as $specialist) {
            $names[$specialist->name] = "p:{$service->id}:{$specialist->id}";
        }

        return new Screen(
            $html."\n\nWho would you like?",
            Keyboard::make()->row(['Any specialist' => "p:{$service->id}:0"])->grid($names, 3)->row(['‹ Back' => 'b']),
        );
    }

    public function days(Service $service, ?Specialist $specialist, ?CarbonImmutable $from = null): Screen
    {
        $today = $this->availability->today();
        $from = $from === null ? $today : $this->availability->localDay($from)->max($today);
        $appointment = Appointment::of($service);
        $days = $this->availability->days($appointment, $specialist, $from, self::DAYS_PER_PAGE, BookingSource::Bot);
        $base = "{$service->id}:".($specialist->id ?? 0);
        $title = self::serviceWith($service->name, $specialist);

        if ($days === []) {
            return $this->noTime($service, $specialist, $from > $today);
        }

        $keyboard = Keyboard::make();
        $buttons = [];

        foreach ($days as $day) {
            $buttons[Format::day($day)] = "d:{$base}:{$day->format('Ymd')}";
        }

        $keyboard->grid($buttons, 2);
        $next = end($days)->addDay();
        $later = $this->availability->days($appointment, $specialist, $next, 1, BookingSource::Bot) !== [];
        $keyboard->row(array_filter([
            '‹ Earlier' => $from > $today ? "p:{$base}" : null,
            'Later dates ›' => $later ? "p:{$base}:{$next->format('Ymd')}" : null,
        ]));

        return new Screen($title."\nPick a day:", $keyboard->row(['‹ Back' => "s:{$service->id}"]));
    }

    public function times(Service $service, ?Specialist $specialist, CarbonImmutable $day, ?string $note = null, int $page = 0): Screen
    {
        $slots = $this->availability->slots(Appointment::of($service), $specialist, $day, BookingSource::Bot);
        $base = "{$service->id}:".($specialist->id ?? 0);
        $title = self::serviceWith($service->name, $specialist);
        $prefix = $note === null ? '' : $note."\n\n";

        if ($slots === []) {
            return new Screen(
                $prefix.$title."\nNo free time left on <b>".Format::day($day).'</b>.',
                Keyboard::make()->row(['Other days' => "p:{$base}", 'Another specialist' => "s:{$service->id}"]),
            );
        }

        [$slots, $earlier, $later] = self::page($slots, $page);
        $buttons = [];

        foreach ($slots as $slot) {
            $buttons[Format::time($slot->startsAt)] = "t:{$base}:{$slot->startsAt->getTimestamp()}";
        }

        $dayData = "d:{$base}:{$day->format('Ymd')}";

        return new Screen(
            $prefix.$title."\n<b>".Format::day($day).'</b>. Pick a time ('.StudioSettings::current()->city().' time):',
            Keyboard::make()
                ->grid($buttons, 4)
                ->row(array_filter([
                    '‹ Earlier times' => $earlier === null ? null : "{$dayData}:{$earlier}",
                    'Later times ›' => $later === null ? null : "{$dayData}:{$later}",
                ]))
                ->row(['‹ Other days' => "p:{$base}"]),
        );
    }

    public function review(Service $service, ?Specialist $specialist, CarbonImmutable $startsAt): Screen
    {
        $base = "{$service->id}:".($specialist->id ?? 0);
        $who = $specialist === null ? 'any free specialist' : Format::text($specialist->name);

        return new Screen(
            "Please check your booking:\n\n<b>".Format::text($service->name).'</b>, '.Format::duration($service->duration_minutes)
                ."\nWith: {$who}\nWhen: ".Format::when($startsAt)
                ."\nWhere: ".Texts::address()
                ."\nPrice: ".Texts::priceNote($service->price_cents),
            Keyboard::make()
                ->row(['Confirm' => "c:{$base}:{$startsAt->getTimestamp()}"])
                ->row(['‹ Back' => "d:{$base}:{$this->availability->localDay($startsAt->setTimezone(StudioSettings::current()->timezone))->format('Ymd')}"]),
        );
    }

    /**
     * The time was taken a moment ago: say so and offer the nearest free one (B01, B02).
     */
    public function taken(Service $service, ?Specialist $specialist, CarbonImmutable $startsAt, ?Slot $nearest, bool $closed = false): Screen
    {
        $base = "{$service->id}:".($specialist->id ?? 0);
        $html = 'Sorry, '.Format::when($startsAt).($closed ? ' is no longer available.' : ' has just been taken.');
        $keyboard = Keyboard::make();

        if ($nearest === null) {
            $html .= "\nThere is no other free time in the next ".StudioSettings::current()->max_days_ahead.' days.';
        } else {
            $html .= "\nThe nearest free time is <b>".Format::when($nearest->startsAt).'</b>.';
            $keyboard->row(['Take '.Format::day($nearest->startsAt).', '.Format::time($nearest->startsAt) => "t:{$base}:{$nearest->startsAt->getTimestamp()}"]);
        }

        return new Screen($html, $keyboard
            ->row(['Other days' => "p:{$base}", 'Another specialist' => "s:{$service->id}"]));
    }

    public function confirmed(Booking $booking): Screen
    {
        return new Screen(
            "<b>You're booked!</b>\n\n".Texts::booking($booking)."\n".Texts::address()."\n".Texts::priceNote($booking->price_cents)
                ."\n\nWe'll send you a reminder before your visit. To move or cancel it, open My bookings.",
            Keyboard::make()->row(['My bookings' => 'l', 'Book another' => 'B']),
        );
    }

    public function limitReached(): Screen
    {
        $limit = StudioSettings::current()->max_future_bookings;

        return new Screen(
            "You already have {$limit} upcoming bookings, the most you can have at once. To book another, cancel or move one in My bookings.",
            Keyboard::make()->row(['My bookings' => 'l']),
        );
    }

    public function bookings(Client $client): Screen
    {
        $bookings = Booking::query()->upcoming()->where('client_id', $client->id)->with('specialist')->orderBy('starts_at')->get();

        if ($bookings->isEmpty()) {
            return new Screen('You have no upcoming bookings.', Keyboard::make()->row(['Book' => 'b']));
        }

        $keyboard = Keyboard::make();

        // One booking: plain buttons. Several: numbered, short enough to fit two in a row.
        if ($bookings->count() === 1) {
            $booking = $bookings->sole();

            return new Screen(
                "<b>Your upcoming booking</b>\n\n".Texts::booking($booking),
                $keyboard->row(['Reschedule' => "r:{$booking->id}", 'Cancel' => "x:{$booking->id}"])->row(['Book' => 'b']),
            );
        }

        $lines = [];

        foreach ($bookings->values() as $index => $booking) {
            $number = $index + 1;
            $lines[] = "{$number}. ".Texts::booking($booking);
            $keyboard->row(["Move #{$number}" => "r:{$booking->id}", "Cancel #{$number}" => "x:{$booking->id}"]);
        }

        return new Screen("<b>Your upcoming bookings</b>\n\n".implode("\n\n", $lines), $keyboard->row(['Book' => 'b']));
    }

    public function cancelAsk(Booking $booking): Screen
    {
        return new Screen(
            "Cancel this booking?\n\n".Texts::booking($booking),
            Keyboard::make()->row(['Yes, cancel' => "xy:{$booking->id}", 'Keep it' => 'l']),
        );
    }

    public function cancelled(Booking $booking): Screen
    {
        return new Screen(
            "Your booking is cancelled:\n\n".Texts::booking($booking),
            Keyboard::make()->row(['Book again' => 'b', 'My bookings' => 'l']),
        );
    }

    /**
     * Too close to the start to change it in the bot (B13).
     */
    public function tooLateToChange(): Screen
    {
        $settings = StudioSettings::current();
        $minutes = $settings->change_deadline_minutes;
        $deadline = $minutes % 60 === 0 ? (intdiv($minutes, 60) === 1 ? 'an hour' : intdiv($minutes, 60).' hours') : Format::duration($minutes);

        return new Screen(
            "Your visit is less than {$deadline} away, so it can't be changed here.\nPlease contact "
                .Format::text($settings->name).' directly: '.Texts::address().'.',
            Keyboard::make()->row(['My bookings' => 'l']),
        );
    }

    public function rescheduleDays(Booking $booking, ?CarbonImmutable $from = null): Screen
    {
        $today = $this->availability->today();
        $from = $from === null ? $today : $this->availability->localDay($from)->max($today);
        $days = $this->availability->days(Appointment::moving($booking), $booking->specialist, $from, self::DAYS_PER_PAGE, BookingSource::Bot);
        $title = 'Move '.Texts::booking($booking);

        if ($days === []) {
            return new Screen(
                $title."\n\n".Format::text($booking->specialist->name).' has no other free time'.($from > $today ? ' after that.' : ' in the next '.StudioSettings::current()->max_days_ahead.' days.')
                    ."\nTo see another specialist, cancel this booking and book again.",
                Keyboard::make()->row(['My bookings' => 'l']),
            );
        }

        $buttons = [];

        foreach ($days as $day) {
            $buttons[Format::day($day)] = "rd:{$booking->id}:{$day->format('Ymd')}";
        }

        $next = end($days)->addDay();
        $later = $this->availability->days(Appointment::moving($booking), $booking->specialist, $next, 1, BookingSource::Bot) !== [];

        return new Screen($title."\n\nPick a new day:", Keyboard::make()
            ->grid($buttons, 2)
            ->row(array_filter([
                '‹ Earlier' => $from > $today ? "r:{$booking->id}" : null,
                'Later dates ›' => $later ? "r:{$booking->id}:{$next->format('Ymd')}" : null,
            ]))
            ->row(['‹ Back' => 'l']));
    }

    public function rescheduleTimes(Booking $booking, CarbonImmutable $day, ?string $note = null, int $page = 0): Screen
    {
        $slots = array_filter(
            $this->availability->slots(Appointment::moving($booking), $booking->specialist, $day, BookingSource::Bot),
            // Its own time is free for it, but moving there changes nothing.
            fn (Slot $slot) => ! $slot->startsAt->equalTo($booking->starts_at),
        );
        $prefix = $note === null ? '' : $note."\n\n";

        if ($slots === []) {
            return new Screen($prefix.'No free time left on <b>'.Format::day($day).'</b>.', Keyboard::make()->row(['Other days' => "r:{$booking->id}"]));
        }

        [$slots, $earlier, $later] = self::page(array_values($slots), $page);
        $buttons = [];

        foreach ($slots as $slot) {
            $buttons[Format::time($slot->startsAt)] = "rt:{$booking->id}:{$slot->startsAt->getTimestamp()}";
        }

        $dayData = "rd:{$booking->id}:{$day->format('Ymd')}";

        return new Screen(
            $prefix.'Move '.Texts::booking($booking)."\n\nNew time on <b>".Format::day($day).'</b> ('.StudioSettings::current()->city().' time):',
            Keyboard::make()
                ->grid($buttons, 4)
                ->row(array_filter([
                    '‹ Earlier times' => $earlier === null ? null : "{$dayData}:{$earlier}",
                    'Later times ›' => $later === null ? null : "{$dayData}:{$later}",
                ]))
                ->row(['‹ Other days' => "r:{$booking->id}"]),
        );
    }

    public function rescheduleReview(Booking $booking, CarbonImmutable $startsAt): Screen
    {
        $day = $this->availability->localDay($startsAt->setTimezone(StudioSettings::current()->timezone));

        return new Screen(
            "Move your booking?\n\n<b>".Format::text($booking->service_name).'</b> with '.Format::text($booking->specialist->name)
                ."\nFrom: ".Format::when($booking->starts_at)."\nTo: <b>".Format::when($startsAt).'</b>',
            Keyboard::make()
                ->row(['Move it' => "rc:{$booking->id}:{$startsAt->getTimestamp()}"])
                ->row(['‹ Back' => "rd:{$booking->id}:{$day->format('Ymd')}"]),
        );
    }

    public function rescheduleTaken(Booking $booking, CarbonImmutable $startsAt, ?Slot $nearest): Screen
    {
        $html = 'Sorry, '.Format::when($startsAt).' has just been taken.';
        $keyboard = Keyboard::make();

        if ($nearest !== null && ! $nearest->startsAt->equalTo($booking->starts_at)) {
            $html .= "\nThe nearest free time is <b>".Format::when($nearest->startsAt).'</b>.';
            $keyboard->row(['Take '.Format::day($nearest->startsAt).', '.Format::time($nearest->startsAt) => "rt:{$booking->id}:{$nearest->startsAt->getTimestamp()}"]);
        }

        return new Screen($html."\nYour booking stays at ".Format::when($booking->starts_at).'.', $keyboard
            ->row(['Other days' => "r:{$booking->id}", 'My bookings' => 'l']));
    }

    public function moved(Booking $booking): Screen
    {
        return new Screen(
            "<b>Moved.</b> Your booking is now:\n\n".Texts::booking($booking)."\n".Texts::address(),
            Keyboard::make()->row(['My bookings' => 'l']),
        );
    }

    /**
     * The day-before reminder after "I'll be there".
     */
    public function attendanceConfirmed(Booking $booking): Screen
    {
        return new Screen(
            Texts::reminder($booking, ReminderKind::DayBefore)."\n\nThanks! See you then.",
            Keyboard::make()->row(['Cancel' => "x:{$booking->id}"]),
        );
    }

    private function noTime(Service $service, ?Specialist $specialist, bool $afterFirstPage): Screen
    {
        $base = "{$service->id}:".($specialist->id ?? 0);
        $horizon = StudioSettings::current()->max_days_ahead;
        $who = $specialist === null ? 'There is' : Format::text($specialist->name).' has';
        $html = "{$who} no free time for <b>".Format::text($service->name).'</b> '.($afterFirstPage ? 'after these dates.' : "in the next {$horizon} days.");
        $others = $specialist !== null && Specialist::offering($service)->whereKeyNot($specialist->id)->exists();

        return new Screen($html, Keyboard::make()
            ->row(array_filter([
                '‹ Earlier' => $afterFirstPage ? "p:{$base}" : null,
                'Any specialist' => $others ? "p:{$service->id}:0" : null,
            ]))
            ->row(['Another specialist' => "s:{$service->id}", 'Another service' => 'b']));
    }

    /**
     * One page of a day's times, and the numbers of the pages before and after it, if any.
     * A page past the end shows the last one: the day may have fewer free times than when the button was made.
     *
     * @param  list<Slot>  $slots
     * @return array{list<Slot>, ?int, ?int}
     */
    private static function page(array $slots, int $page): array
    {
        $last = max(0, intdiv(count($slots) - 1, self::TIMES_PER_PAGE));
        $page = min(max(0, $page), $last);

        return [
            array_slice($slots, $page * self::TIMES_PER_PAGE, self::TIMES_PER_PAGE),
            $page > 0 ? $page - 1 : null,
            $page < $last ? $page + 1 : null,
        ];
    }

    private static function serviceLine(Service $service): string
    {
        return $service->name.' · '.Format::duration($service->duration_minutes).' · '.Format::price($service->price_cents);
    }

    private static function serviceWith(string $service, ?Specialist $specialist): string
    {
        return '<b>'.Format::text($service).'</b> with '.($specialist === null ? 'any free specialist' : Format::text($specialist->name));
    }
}
