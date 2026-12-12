<?php

namespace App\Models;

use App\Enums\Actor;
use App\Enums\EventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The event log: what happened, to which booking, when and who did it. Times in data are UTC.
 *
 * @property EventType $type
 * @property Actor $actor
 * @property array<string, mixed>|null $data
 */
#[Fillable(['type', 'actor', 'user_id', 'client_id', 'booking_id', 'data'])]
class EventLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @param  array<string, mixed>  $data  Details without personal data
     */
    public static function record(
        EventType $type,
        Actor $actor,
        ?Booking $booking = null,
        ?Client $client = null,
        array $data = [],
        ?User $user = null,
    ): self {
        return self::query()->create([
            'type' => $type,
            'actor' => $actor,
            'user_id' => $user?->id,
            'booking_id' => $booking?->id,
            'client_id' => $client->id ?? $booking?->client_id,
            'data' => $data === [] ? null : $data,
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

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
            'type' => EventType::class,
            'actor' => Actor::class,
            'data' => 'array',
        ];
    }
}
