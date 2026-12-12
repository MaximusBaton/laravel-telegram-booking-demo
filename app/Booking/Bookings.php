<?php

namespace App\Booking;

use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\Client;
use App\Models\EventLog;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\StudioSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Makes, moves and cancels bookings, for the bot and the admin panel alike.
 *
 * A time is checked and taken in one transaction while the specialist's row is locked, so two people
 * cannot get the same time (B01). Locks are taken first, before any plain read in the transaction:
 * MySQL takes its snapshot at the first plain read, and a snapshot taken before the lock would not
 * show a booking that a competitor committed while we waited. Lock order is always the client,
 * then specialists by ID, so two transactions never wait for each other in a circle.
 */
final class Bookings
{
    public function __construct(
        private readonly Availability $availability,
        private readonly Reminders $reminders,
    ) {}

    /**
     * Books a time. Without a specialist, any specialist who does the service and is free at that time;
     * of those, the one with the fewest bookings that day.
     *
     * With a request key, the same request made again (a double press, a repeated update) returns the
     * booking it made the first time; $booking->wasRecentlyCreated tells the two apart (B03).
     *
     * @throws BookingRefused
     */
    public function book(
        Client $client,
        Service $service,
        ?Specialist $specialist,
        CarbonImmutable $startsAt,
        BookingSource $source,
        ?string $requestKey = null,
        ?User $admin = null,
    ): Booking {
        $startsAt = $startsAt->utc();
        // Read before the transaction starts: see the class comment.
        $candidateIds = $specialist !== null ? [$specialist->id] : Specialist::offering($service)->pluck('id')->map(intval(...))->all();

        return DB::transaction(function () use ($client, $service, $candidateIds, $startsAt, $source, $requestKey, $admin) {
            $this->lockClient($client->id);
            $this->lockSpecialists($candidateIds);

            if ($requestKey !== null) {
                $earlier = Booking::query()->where('request_key', $requestKey)->first();

                if ($earlier !== null) {
                    return $earlier;
                }
            }

            $service = Service::query()->findOrFail($service->id);

            if (! $service->is_active) {
                throw new BookingRefused(Refusal::ServiceUnavailable);
            }

            $settings = StudioSettings::current();

            if ($source === BookingSource::Bot && Booking::query()->upcoming()->where('client_id', $client->id)->count() >= $settings->max_future_bookings) {
                throw new BookingRefused(Refusal::LimitReached);
            }

            $appointment = Appointment::of($service);
            $chosen = $this->choose($candidateIds, $appointment, $startsAt, $source, count($candidateIds) > 1);
            $endsAt = $startsAt->addMinutes($service->duration_minutes);

            $booking = Booking::query()->create([
                'client_id' => $client->id,
                'specialist_id' => $chosen->id,
                'service_id' => $service->id,
                'service_name' => $service->name,
                'duration_minutes' => $service->duration_minutes,
                'buffer_minutes' => $service->buffer_minutes,
                'price_cents' => $service->price_cents,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'blocked_until' => $endsAt->addMinutes($service->buffer_minutes),
                'status' => BookingStatus::Confirmed,
                'source' => $source,
                'request_key' => $requestKey,
            ]);

            $this->reminders->plan($booking);

            EventLog::record(EventType::BookingCreated, self::actor($source), $booking, data: [
                'specialist_id' => $chosen->id,
                'service_id' => $service->id,
                'starts_at' => $startsAt->toIso8601ZuluString(),
            ], user: $admin);

            return $booking;
        });
    }

    /**
     * Moves a booking to another time with the same specialist and service. The old time is released only
     * together with taking the new one: if the new time is not free, the booking stays as it was (B07).
     * The booking's own old time does not stand in the way, and moving does not count towards the limit.
     *
     * @throws BookingRefused
     */
    public function reschedule(Booking $booking, CarbonImmutable $startsAt, BookingSource $source, ?User $admin = null): Booking
    {
        $startsAt = $startsAt->utc();

        return DB::transaction(function () use ($booking, $startsAt, $source, $admin) {
            $this->lockClient($booking->client_id);
            $this->lockSpecialists([$booking->specialist_id]);
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            $this->assertChangeable($booking, $source);

            // The same move asked for twice.
            if ($booking->starts_at->equalTo($startsAt)) {
                return $booking;
            }

            $appointment = Appointment::moving($booking);
            $refusal = $this->availability->check($booking->specialist, $appointment, $startsAt, $source);

            if ($refusal !== null) {
                throw new BookingRefused($refusal, $this->alternative($refusal, $appointment, $booking->specialist, $startsAt, $source));
            }

            $from = $booking->starts_at;
            $endsAt = $startsAt->addMinutes($booking->duration_minutes);

            $booking->update([
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'blocked_until' => $endsAt->addMinutes($booking->buffer_minutes),
                // The client confirmed the old time, not this one.
                'client_confirmed_at' => null,
                // A problem with the old time is gone with it.
                'attention' => in_array($booking->attention, [Attention::OutsideHours, Attention::DayClosed], true) ? null : $booking->attention,
            ]);

            $this->reminders->plan($booking);

            EventLog::record(EventType::BookingRescheduled, self::actor($source), $booking, data: [
                'from' => $from->toIso8601ZuluString(),
                'to' => $startsAt->toIso8601ZuluString(),
            ], user: $admin);

            return $booking;
        });
    }

    /**
     * Cancels a booking and frees its time. Cancelling it again changes nothing.
     *
     * @throws BookingRefused
     */
    public function cancel(Booking $booking, BookingSource $source, ?User $admin = null): Booking
    {
        return DB::transaction(function () use ($booking, $source, $admin) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status === BookingStatus::Cancelled) {
                return $booking;
            }

            $this->assertChangeable($booking, $source);
            $this->markCancelled($booking, self::actor($source), $admin);

            return $booking;
        });
    }

    /**
     * Marks a visit that has started as completed or as a no-show. Only the admin does this, and may
     * correct one to the other.
     *
     * @throws BookingRefused
     */
    public function markAttendance(Booking $booking, BookingStatus $status, User $admin): Booking
    {
        if (! in_array($status, [BookingStatus::Completed, BookingStatus::NoShow], true)) {
            throw new LogicException("Not an attendance status: {$status->value}");
        }

        return DB::transaction(function () use ($booking, $status, $admin) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status === BookingStatus::Cancelled) {
                throw new BookingRefused(Refusal::NotChangeable);
            }

            if ($booking->starts_at > CarbonImmutable::now()) {
                throw new BookingRefused(Refusal::NotStarted);
            }

            if ($booking->status !== $status) {
                $booking->update(['status' => $status]);
                EventLog::record($status === BookingStatus::Completed ? EventType::BookingCompleted : EventType::BookingNoShow, Actor::Admin, $booking, user: $admin);
            }

            return $booking;
        });
    }

    /**
     * For callers that already hold the specialist's lock (closing a day).
     *
     * @param  array<string, mixed>  $data
     */
    public function markCancelled(Booking $booking, Actor $actor, ?User $admin = null, array $data = []): void
    {
        $booking->update(['status' => BookingStatus::Cancelled, 'cancelled_at' => CarbonImmutable::now()]);
        $this->reminders->dropOutdated($booking);

        EventLog::record(EventType::BookingCancelled, $actor, $booking, data: $data + [
            'starts_at' => $booking->starts_at->toIso8601ZuluString(),
        ], user: $admin);
    }

    /**
     * The lock every change to a specialist's calendar takes: booking, moving, closing a day.
     * Always in ascending ID order, so two bookings for "any specialist" lock the same rows in the
     * same order and cannot deadlock.
     *
     * @param  array<int, int|string>|null  $specialistIds  Null: every specialist (the whole studio)
     */
    public function lockSpecialists(?array $specialistIds): void
    {
        Specialist::query()
            ->when($specialistIds !== null, fn ($query) => $query->whereKey($specialistIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * The specialist who takes the booking: the only candidate, or of several, a free one with the fewest
     * bookings that day, then in the studio's order.
     *
     * @param  array<int, int>  $candidateIds
     */
    private function choose(array $candidateIds, Appointment $appointment, CarbonImmutable $startsAt, BookingSource $source, bool $anySpecialist): Specialist
    {
        $candidates = Specialist::query()->whereKey($candidateIds)->orderBy('sort_order')->orderBy('id')->get();
        $refusals = [];
        $free = [];

        foreach ($candidates as $candidate) {
            $refusal = $this->availability->check($candidate, $appointment, $startsAt, $source);

            if ($refusal === null) {
                $free[] = $candidate;
            } else {
                $refusals[] = $refusal;
            }
        }

        if ($free === []) {
            // For "any specialist", a taken time is the reason worth telling.
            $refusal = in_array(Refusal::Taken, $refusals, true) ? Refusal::Taken : ($refusals[0] ?? Refusal::SpecialistUnavailable);

            throw new BookingRefused($refusal, $this->alternative($refusal, $appointment, $anySpecialist ? null : $candidates->first(), $startsAt, $source));
        }

        if (count($free) === 1) {
            return $free[0];
        }

        $timezone = StudioSettings::current()->timezone;
        $dayStart = $startsAt->setTimezone($timezone)->startOfDay();
        $counts = Booking::query()
            ->occupying()
            ->whereIn('specialist_id', array_map(fn (Specialist $specialist) => $specialist->id, $free))
            ->where('starts_at', '>=', $dayStart->utc())
            ->where('starts_at', '<', $dayStart->addDay()->utc())
            ->selectRaw('specialist_id, count(*) as bookings')
            ->groupBy('specialist_id')
            ->pluck('bookings', 'specialist_id');

        // A stable sort keeps the studio's order among equals.
        usort($free, fn (Specialist $a, Specialist $b) => (int) ($counts[$a->id] ?? 0) <=> (int) ($counts[$b->id] ?? 0));

        return $free[0];
    }

    /**
     * When the time was there a moment ago, the nearest free one instead.
     */
    private function alternative(Refusal $refusal, Appointment $appointment, ?Specialist $specialist, CarbonImmutable $startsAt, BookingSource $source): ?Slot
    {
        if (! in_array($refusal, [Refusal::Taken, Refusal::Closed], true)) {
            return null;
        }

        return $this->availability->nearest($appointment, $specialist, $startsAt, $source);
    }

    /**
     * @throws BookingRefused
     */
    private function assertChangeable(Booking $booking, BookingSource $source): void
    {
        $now = CarbonImmutable::now();

        if ($booking->status !== BookingStatus::Confirmed || $booking->starts_at <= $now) {
            throw new BookingRefused(Refusal::NotChangeable);
        }

        // In the bot, only until a while before the start; then the client calls the studio (B13).
        if ($source === BookingSource::Bot && $booking->starts_at < $now->addMinutes(StudioSettings::current()->change_deadline_minutes)) {
            throw new BookingRefused(Refusal::TooLateToChange);
        }
    }

    private function lockClient(int $clientId): void
    {
        Client::query()->whereKey($clientId)->lockForUpdate()->first(['id']);
    }

    private static function actor(BookingSource $source): Actor
    {
        return $source === BookingSource::Bot ? Actor::Client : Actor::Admin;
    }
}
