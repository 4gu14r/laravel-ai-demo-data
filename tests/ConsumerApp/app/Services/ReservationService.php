<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Reservation;
use App\Models\Venue;

class ReservationService
{
    public function reserve(Venue $venue, string $reference): Reservation
    {
        return Reservation::query()->create([
            'venue_id' => $venue->getKey(),
            'reference' => $reference,
            'status' => 'pending',
        ]);
    }

    public function confirm(Reservation $reservation): Reservation
    {
        if (config('app.fail_reservation_confirmation', false)) {
            throw new \RuntimeException('Synthetic reservation confirmation failure.');
        }

        $reservation->update(['status' => 'confirmed']);

        return $reservation;
    }
}
