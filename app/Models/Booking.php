<?php

namespace App\Models;

use App\Enums\Attention;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Times are UTC. The service's name, duration, buffer and price are copied in when the booking is made.
 *
 * @property int $client_id
 * @property int $specialist_id
 * @property int $service_id
 * @property string $service_name
 * @property int $duration_minutes
 * @property int $buffer_minutes
 * @property int $price_cents
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $blocked_until
 * @property BookingStatus $status
 * @property BookingSource $source
 * @property string|null $request_key
 * @property Attention|null $attention
 * @property CarbonImmutable|null $client_confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property-read Client $client
 * @property-read Specialist $specialist
 * @property-read Service $service
 * @property-read Collection<int, BookingReminder> $reminders
 */
#[Fillable([
    'client_id', 'specialist_id', 'service_id', 'service_name', 'duration_minutes', 'buffer_minutes', 'price_cents',
    'starts_at', 'ends_at', 'blocked_until', 'status', 'source', 'request_key', 'attention',
    'client_confirmed_at', 'cancelled_at',
])]
class Booking extends Model
{
    /**
     * Bookings that keep their specialist busy: all but cancelled ones.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOccupying(Builder $query): Builder
    {
        return $query->whereIn('status', BookingStatus::occupying());
    }

    /**
     * Confirmed bookings still to come.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('status', BookingStatus::Confirmed)->where('starts_at', '>', now());
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<Specialist, $this>
     */
    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return HasMany<BookingReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(BookingReminder::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'specialist_id' => 'integer',
            'service_id' => 'integer',
            'duration_minutes' => 'integer',
            'buffer_minutes' => 'integer',
            'price_cents' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'blocked_until' => 'immutable_datetime',
            'status' => BookingStatus::class,
            'source' => BookingSource::class,
            'attention' => Attention::class,
            'client_confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
