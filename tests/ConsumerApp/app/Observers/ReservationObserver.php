<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Reservation;
use App\Models\ReservationTimeline;

class ReservationObserver
{
    public function created(Reservation $reservation): void
    {
        ReservationTimeline::create([
            'reservation_id' => $reservation->getKey(),
            'event' => 'created:'.$reservation->status,
        ]);
    }

    public function updated(Reservation $reservation): void
    {
        ReservationTimeline::create([
            'reservation_id' => $reservation->getKey(),
            'event' => 'updated:'.$reservation->status,
        ]);
    }
}
