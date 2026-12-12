<?php

namespace App\Booking;

use App\Bot\Notifications;
use App\Enums\Actor;
use App\Enums\Attention;
use App\Enums\EventType;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Specialist;
use App\Models\TimeOff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Closing a period for one specialist or the whole studio. Bookings in it never disappear silently:
 * the admin sees them first and decides (B10).
 */
final class TimeOffs
{
    public function __construct(
        private readonly Bookings $bookings,
        private readonly Notifications $notifications,
        private readonly ScheduleChecks $checks,
    ) {}

    /**
     * Upcoming bookings in the period: what the admin sees before saving.
     *
     * @return Collection<int, Booking>
     */
    public function affected(?Specialist $specialist, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return Booking::query()
            ->upcoming()
            ->when($specialist !== null, fn ($query) => $query->where('specialist_id', $specialist?->id))
            ->where('starts_at', '<', $until->utc())
            ->where('blocked_until', '>', $from->utc())
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Saves the time off and applies the admin's decision to the bookings in it.
     *
     * It takes the same specialist locks as booking does, so a client booking at the same moment either
     * finishes first and shows up among the affected bookings, or waits and is then refused.
     *
     * @param  array<int, int>  $seenBookingIds  The affected bookings the admin was shown
     * @return array{TimeOff, Collection<int, Booking>} The time off and the bookings it affected
     *
     * @throws AffectedBookingsChanged when a booking the admin did not see is in the period
     */
    public function close(
        ?Specialist $specialist,
        CarbonImmutable $from,
        CarbonImmutable $until,
        ?string $reason,
        AffectedBookings $decision,
        array $seenBookingIds,
        ?User $admin = null,
    ): array {
        return DB::transaction(function () use ($specialist, $from, $until, $reason, $decision, $seenBookingIds, $admin) {
            // Locks first, as in Bookings. The whole studio: every specialist.
            $this->bookings->lockSpecialists($specialist !== null ? [$specialist->id] : null);

            $affected = $this->affected($specialist, $from, $until);
            $unseen = $affected->filter(fn (Booking $booking) => ! in_array($booking->id, $seenBookingIds, true));

            if ($unseen->isNotEmpty()) {
                throw new AffectedBookingsChanged($affected);
            }

            $timeOff = TimeOff::query()->create([
                'specialist_id' => $specialist?->id,
                'starts_at' => $from->utc(),
                'ends_at' => $until->utc(),
                'reason' => $reason,
            ]);

            foreach ($affected as $booking) {
                if ($decision === AffectedBookings::Cancel) {
                    $this->bookings->markCancelled($booking, Actor::Admin, $admin, ['reason' => 'time_off', 'time_off_id' => $timeOff->id]);
                    // Queued with the transaction: sent only if the closing is saved.
                    $this->notifications->cancelledByStudio($booking);
                } else {
                    $booking->update(['attention' => Attention::DayClosed]);
                    EventLog::record(EventType::BookingKeptOnClosedDay, Actor::Admin, $booking, data: ['time_off_id' => $timeOff->id], user: $admin);
                }
            }

            EventLog::record(EventType::TimeOffCreated, Actor::Admin, data: [
                'time_off_id' => $timeOff->id,
                'specialist_id' => $specialist?->id,
                'from' => $from->utc()->toIso8601ZuluString(),
                'until' => $until->utc()->toIso8601ZuluString(),
                'bookings' => $affected->count(),
                'decision' => $decision->value,
            ], user: $admin);

            return [$timeOff, $affected];
        });
    }

    /**
     * Opens the period again. Bookings kept in it lose their "closed day" mark, unless another time off
     * still covers them. Returns how many are back to normal.
     */
    public function remove(TimeOff $timeOff, ?User $admin = null): int
    {
        return DB::transaction(function () use ($timeOff, $admin) {
            $specialist = $timeOff->specialist;
            $this->bookings->lockSpecialists($specialist !== null ? [$specialist->id] : null);

            $kept = $this->affected($specialist, $timeOff->starts_at, $timeOff->ends_at)
                ->where('attention', Attention::DayClosed);

            EventLog::record(EventType::TimeOffRemoved, Actor::Admin, data: [
                'specialist_id' => $timeOff->specialist_id,
                'from' => $timeOff->starts_at->toIso8601ZuluString(),
                'until' => $timeOff->ends_at->toIso8601ZuluString(),
            ], user: $admin);
            $timeOff->delete();

            $cleared = 0;

            foreach ($kept as $booking) {
                $stillClosed = TimeOff::query()
                    ->where(fn ($query) => $query->whereNull('specialist_id')->orWhere('specialist_id', $booking->specialist_id))
                    ->where('starts_at', '<', $booking->blocked_until)
                    ->where('ends_at', '>', $booking->starts_at)
                    ->exists();

                if ($stillClosed) {
                    continue;
                }

                $booking->update(['attention' => null]);
                $cleared++;
            }

            // Hours may have changed meanwhile, or a specialist been switched off: marked as usual.
            foreach ($kept->pluck('specialist')->unique('id') as $bookingSpecialist) {
                $this->checks->recheck($bookingSpecialist);
            }

            return $cleared;
        });
    }
}
