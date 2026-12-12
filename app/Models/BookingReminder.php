<?php

namespace App\Models;

use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $booking_id
 * @property ReminderKind $kind
 * @property CarbonImmutable $for_starts_at UTC
 * @property CarbonImmutable $due_at UTC
 * @property ReminderStatus $status
 * @property CarbonImmutable|null $sent_at
 * @property-read Booking $booking
 */
#[Fillable(['booking_id', 'kind', 'for_starts_at', 'due_at', 'status', 'sent_at'])]
class BookingReminder extends Model
{
    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'kind' => ReminderKind::class,
            'for_starts_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'status' => ReminderStatus::class,
            'sent_at' => 'immutable_datetime',
        ];
    }
}
