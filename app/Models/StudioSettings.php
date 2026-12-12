<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The studio and its booking rules: a single row.
 *
 * @property string $name
 * @property string $address
 * @property string $timezone
 * @property string $currency
 * @property int $min_notice_minutes
 * @property int $max_days_ahead
 * @property int $bot_slot_step_minutes
 * @property int $max_future_bookings
 * @property int $change_deadline_minutes
 * @property int|null $notification_chat_id
 */
#[Fillable([
    'name', 'address', 'timezone', 'currency', 'min_notice_minutes', 'max_days_ahead',
    'bot_slot_step_minutes', 'max_future_bookings', 'change_deadline_minutes', 'notification_chat_id',
])]
class StudioSettings extends Model
{
    /**
     * Steps of the admin panel's time picker, in minutes.
     */
    public const ADMIN_SLOT_STEP_MINUTES = 15;

    /**
     * The values for the demo.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'name' => 'Sample Studio',
        'address' => '1 Example Street, Berlin',
        'timezone' => 'Europe/Berlin',
        'currency' => 'EUR',
        'min_notice_minutes' => 120,
        'max_days_ahead' => 30,
        'bot_slot_step_minutes' => 30,
        'max_future_bookings' => 3,
        'change_deadline_minutes' => 180,
    ];

    public static function current(): self
    {
        return self::query()->oldest('id')->first() ?? self::query()->create();
    }

    /**
     * The city of the time zone, shown next to times: "Berlin".
     */
    public function city(): string
    {
        return str_replace('_', ' ', substr($this->timezone, (int) strrpos($this->timezone, '/') + 1));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_notice_minutes' => 'integer',
            'max_days_ahead' => 'integer',
            'bot_slot_step_minutes' => 'integer',
            'max_future_bookings' => 'integer',
            'change_deadline_minutes' => 'integer',
            'notification_chat_id' => 'integer',
        ];
    }
}
