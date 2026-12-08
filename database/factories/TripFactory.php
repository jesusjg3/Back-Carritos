<?php

namespace Database\Factories;

use App\Models\State;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Trip>
 */
class TripFactory extends Factory
{
    public function definition(): array
    {
        return [
            'driver_id' => null,
            'state_id' => State::REQUESTED,
            'origin_lat' => -0.9525,
            'origin_lng' => -80.7450,
            'origin_address' => fake()->streetAddress(),
            'destination_lat' => -0.9400,
            'destination_lng' => -80.7300,
            'destination_address' => fake()->streetAddress(),
            'distance' => 1.2,
            'passengers_count' => 1,
        ];
    }
}
