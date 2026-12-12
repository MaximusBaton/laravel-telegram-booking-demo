<?php

namespace Database\Factories;

use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Haircut',
            'duration_minutes' => 60,
            'buffer_minutes' => 0,
            'price_cents' => 3000,
            'is_active' => true,
        ];
    }
}
