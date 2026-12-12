<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An update the simulator sent to the webhook.
 *
 * @property int $user_id
 * @property string $type
 * @property array<string, mixed> $payload
 */
#[Fillable(['user_id', 'type', 'payload'])]
class SimulatedUpdate extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'payload' => 'array',
        ];
    }
}
