<?php

namespace App\Support;

use App\Models\TripPassenger;
use Illuminate\Support\Collection;

class TripPassengerPayload
{
    /**
     * Passengers are broadcast to every rider channel of a shared trip, so only the data
     * a co-rider may see goes out: no phone number and no pickup point.
     */
    public static function forRiders(Collection $passengers): array
    {
        return $passengers
            ->filter(fn ($passenger) => in_array($passenger->pivot->status ?? null, TripPassenger::ACTIVE_STATUSES, true))
            ->map(fn ($passenger) => [
                'id' => $passenger->id,
                'name' => $passenger->name,
                'status' => $passenger->pivot->status,
            ])
            ->values()
            ->all();
    }
}
