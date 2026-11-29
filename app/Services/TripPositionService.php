<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Models\Trip;
use App\Models\TripPosition;
use App\Models\User;
use App\Models\State;
use App\Repositories\TripPositionRepository;
use App\Repositories\TripRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class TripPositionService
{
    protected TripPositionRepository $tripPositionRepo;
    protected TripRepository $tripRepo;

    public function __construct(
        TripPositionRepository $tripPositionRepo,
        TripRepository $tripRepo
    ) {
        $this->tripPositionRepo = $tripPositionRepo;
        $this->tripRepo = $tripRepo;
    }

    public function storePosition(int $tripId, User $user, float $lat, float $lng, string $type): TripPosition
    {
        $trip = $this->tripRepo->find($tripId);



        if ($trip->driver_id !== $user->id) {
            throw new DomainException('No autorizado para enviar posición de esta carrera.', DomainException::FORBIDDEN);
        }

        if (!in_array($trip->state_id, [State::ACCEPTED, State::STARTED], true)) {
            throw new DomainException('Solo se puede enviar posición en un viaje activo.', DomainException::BAD_REQUEST);
        }

        return $this->tripPositionRepo->create([
            'trip_id' => $trip->id,
            'lat' => $lat,
            'lng' => $lng,
            'type' => $type,
        ]);
    }
}


