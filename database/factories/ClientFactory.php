<?php

namespace Database\Factories;

use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'telegram_id' => fake()->unique()->numberBetween(5_100_000_100, 5_199_999_999),
            'name' => fake()->randomElement(['Anna', 'Alex', 'Maria']),
            'can_message' => true,
        ];
    }

    /**
     * A client the admin booked by phone: no Telegram.
     */
    public function byPhone(): static
    {
        return $this->state(['telegram_id' => null]);
    }
}
