<?php

namespace App\Models;

use Database\Factories\SpecialistFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $name
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Collection<int, WorkingHours> $workingHours
 */
#[Fillable(['name', 'is_active', 'sort_order'])]
class Specialist extends Model
{
    /** @use HasFactory<SpecialistFactory> */
    use HasFactory;

    /**
     * Active specialists who do the service, in the studio's order.
     *
     * @return Builder<self>
     */
    public static function offering(Service $service): Builder
    {
        return self::query()
            ->where('is_active', true)
            ->whereHas('services', fn (Builder $query) => $query->whereKey($service->id))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * @return BelongsToMany<Service, $this>
     */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    /**
     * @return HasMany<WorkingHours, $this>
     */
    public function workingHours(): HasMany
    {
        return $this->hasMany(WorkingHours::class);
    }

    /**
     * @return HasMany<TimeOff, $this>
     */
    public function timeOffs(): HasMany
    {
        return $this->hasMany(TimeOff::class);
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
