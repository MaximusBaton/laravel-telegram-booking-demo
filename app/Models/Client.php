<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int|null $telegram_id Empty for clients booked by phone
 * @property string $name
 * @property string|null $username
 * @property string|null $phone Only the studio enters it; the bot never asks
 * @property bool $can_message
 * @property CarbonImmutable|null $erased_at
 */
#[Fillable(['telegram_id', 'name', 'username', 'phone', 'can_message', 'erased_at'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function canBeMessaged(): bool
    {
        return $this->telegram_id !== null && $this->can_message;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'can_message' => 'boolean',
            'erased_at' => 'immutable_datetime',
        ];
    }
}
