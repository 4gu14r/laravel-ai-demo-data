<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\ReservationObserver;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = ['venue_id', 'reference', 'status'];

    protected static function booted(): void
    {
        static::observe(ReservationObserver::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }
}
