<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Reservation;
use App\Models\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    protected $model = Reservation::class;

    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'reference' => 'RS-'.fake()->unique()->numerify('#####'),
            'status' => 'pending',
        ];
    }
}
