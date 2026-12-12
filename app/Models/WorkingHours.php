<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stretch of a specialist's working day, in the studio's local time ("09:00:00" to "13:00:00").
 *
 * @property int $specialist_id
 * @property int $weekday ISO: 1 is Monday, 7 is Sunday
 * @property string $starts_at
 * @property string $ends_at
 */
#[Fillable(['specialist_id', 'weekday', 'starts_at', 'ends_at'])]
class WorkingHours extends Model
{
    /**
     * @return BelongsTo<Specialist, $this>
     */
    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'specialist_id' => 'integer',
            'weekday' => 'integer',
        ];
    }
}
