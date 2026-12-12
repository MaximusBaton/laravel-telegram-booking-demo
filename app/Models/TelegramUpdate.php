<?php

namespace App\Models;

use App\Enums\UpdateStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * An update received from Telegram, stored before it is processed.
 *
 * @property array<string, mixed> $payload
 * @property UpdateStatus $status
 * @property Carbon|null $processed_at
 */
#[Fillable(['update_id', 'type', 'from_id', 'payload', 'status', 'error', 'processed_at'])]
class TelegramUpdate extends Model
{
    use Prunable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'update_id' => 'integer',
            'from_id' => 'integer',
            'payload' => 'array',
            'status' => UpdateStatus::class,
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Updates hold names and message texts: keep them only a week after processing or failing.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('status', '!=', UpdateStatus::Pending)
            ->where('updated_at', '<', now()->subDays(7));
    }
}
