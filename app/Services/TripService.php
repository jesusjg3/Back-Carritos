<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Repositories\TripRepository;
use App\Repositories\AssignmentRepository;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\State;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use App\Events\NewTripRequest;
use App\Events\TripTaken;
use App\Events\TripAccepted;
use App\Events\TripStarted;
use App\Events\TripFinished;
use App\Events\TripCancelled;
use App\Events\PassengerBoarded;
use App\Events\PassengerDroppedOff;
use App\Events\PassengerCancelledTrip;
use App\Events\PassengerJoinRequested;
use App\Helpers\GeoHelper;
use App\Jobs\SendPushNotificationJob;

class TripService
{
    private const CARPOOL_DESTINATION_RADIUS_METERS = 150;
    private const METERS_PER_KILOMETER = 1000;
    private const VEHICLE_IN_EVENT_MESSAGE = 'Tu vehículo participa en un evento y no puede aceptar viajes de pasajeros.';
    private const AUTO_RETRY_REASON = 'auto_retry';

    protected TripRepository $tripRepo;
    protected AssignmentRepository $assignmentRepo;
    protected StatesService $statesService;
    protected ExpoPushService $pushService;
    protected LocationService $locationService;

    public function __construct(
        TripRepository $tripRepo,
        AssignmentRepository $assignmentRepo,
        StatesService $statesService, 
        ExpoPushService $pushService,
        LocationService $locationService
    ) {
        $this->locationService = $locationService;
        $this->tripRepo = $tripRepo;
        $this->assignmentRepo = $assignmentRepo;
        $this->statesService = $statesService;
        $this->pushService = $pushService;
    }

    public function getAllStates()
    {
        return $this->statesService->getAllStates();
    }

    public function getAllAdminTrips(int $perPage = 10, ?string $search = null, ?string $stateName = null)
    {
        $paginator = $this->tripRepo->getAllWithRelations($perPage, $search, $stateName);
        
        $paginator->getCollection()->transform(function ($trip) {
            return [
                'id' => $trip->id,
                'origin_lat' => $trip->origin_lat,
                'origin_lng' => $trip->origin_lng,
                'origin_address' => $trip->origin_address,
                'destination_lat' => $trip->destination_lat,
                'destination_lng' => $trip->destination_lng,
                'destination_address' => $trip->destination_address,
                'distance' => $trip->distance,
                'passengers_count' => $trip->passengers_count,
                'state_id' => $trip->state_id,
                'created_at' => $trip->created_at,
                'updated_at' => $trip->updated_at,
                'state' => $trip->state ? ['state_name' => $trip->state->state_name] : null,
                'driver' => $trip->driver ? ['name' => $trip->driver->name] : null,
                'vehicle' => $trip->vehicle
                    ? ['plate' => $trip->vehicle->plate, 'brand' => $trip->vehicle->brand, 'model' => $trip->vehicle->model]
                    : null,
                'accepted_at' => $trip->accepted_at,
                'started_at' => $trip->started_at,
                'finished_at' => $trip->finished_at,
                'passengers' => $trip->passengers->map(function ($passengerItem) {
                    return [
                        'id' => $passengerItem->id,
                        'name' => $passengerItem->name,
                        'pivot' => ['status' => $passengerItem->pivot->status]
                    ];
                })->toArray(),
                'ratings' => $trip->ratings->map(function ($ratingItem) {
                    return [
                        'id' => $ratingItem->id,
                        'rating' => $ratingItem->rating,
                        'comment' => $ratingItem->comment,
                        'emitter' => $ratingItem->emitter ? ['name' => $ratingItem->emitter->name] : null
                    ];
                })->toArray(),
            ];
        });

        $stats = $this->tripRepo->getStats();

        $result = $paginator->toArray();
        $result['total_registrados'] = $stats['total_registrados'];
        $result['total_terminados'] = $stats['total_terminados'];
        $result['total_cancelados'] = $stats['total_cancelados'];

        return $result;
    }

    public function requestTrip(array $data, User $user)
    {
        if ($this->tripRepo->getCurrentActiveTripForUser($user->id)) {
            throw new DomainException('Ya tienes un viaje activo.', DomainException::CONFLICT);
        }

        $data['distance'] = $this->calculateTripDistanceKm($data);

        // La evaluación de desvío con OSRM hace una llamada HTTP externa: se ejecuta FUERA de la
        // transacción para no retener la conexión de PostgreSQL ante latencia o fallos de red.
        $matchedTripId = $this->findCompatibleTripId($data, $user);

        return DB::transaction(function () use ($data, $user, $matchedTripId) {
            // Bloquear la fila del usuario serializa las solicitudes simultáneas (doble toque);
            // sin el bloqueo ambas pasan la verificación y se crean dos viajes.
            $this->tripRepo->lockUser($user->id);

            if ($this->tripRepo->getCurrentActiveTripForUser($user->id)) {
                throw new DomainException('Ya tienes un viaje activo.', DomainException::CONFLICT);
            }

            $pickupData = [
                'pickup_lat' => $data['origin_lat'] ?? null,
                'pickup_lng' => $data['origin_lng'] ?? null,
                'pickup_address' => $data['origin_address'] ?? null,
                'passengers_count' => $data['passengers_count'] ?? 1,
            ];

            $joinedTrip = $matchedTripId !== null ? $this->joinStartedTrip($matchedTripId, $user, $data, $pickupData) : null;

            return $joinedTrip ?? $this->createRequestedTrip($data, $user, $pickupData);
        });
    }

    /**
     * Carpool matching uses coordinates, not address text: the same place is typed in many ways.
     * Without a known driver position the detour cannot be checked, so the candidate is rejected.
     */
    private function findCompatibleTripId(array $data, User $user): ?int
    {
        $candidateTrips = $this->tripRepo->findActiveTripsForRoute($data['passengers_count'] ?? 1, $user->id);

        foreach ($candidateTrips as $candidateTrip) {
            $distanceMeters = GeoHelper::calculateDistanceKm(
                (float) $data['destination_lat'],
                (float) $data['destination_lng'],
                (float) $candidateTrip->destination_lat,
                (float) $candidateTrip->destination_lng
            ) * self::METERS_PER_KILOMETER;

            if ($distanceMeters > self::CARPOOL_DESTINATION_RADIUS_METERS) {
                continue;
            }

            $driverLocation = $this->tripRepo->getDriverLocation($candidateTrip->driver_id);
            if (!$driverLocation || !GeoHelper::isDetourValid(
                (float) $driverLocation['latitude'],
                (float) $driverLocation['longitude'],
                (float) $data['origin_lat'],
                (float) $data['origin_lng'],
                (float) $candidateTrip->destination_lat,
                (float) $candidateTrip->destination_lng
            )) {
                continue;
            }

            return $candidateTrip->id;
        }

        return null;
    }

    private function joinStartedTrip(int $tripId, User $user, array $data, array $pickupData): ?array
    {
        $trip = $this->tripRepo->findLocked($tripId);

        // El viaje pudo terminar mientras se evaluaba el desvío: se crea uno nuevo en su lugar.
        if ($trip->state_id !== State::STARTED) {
            return null;
        }

        $existingPassenger = $this->tripRepo->getPassengerInTrip($trip->id, $user->id);

        if (!$existingPassenger) {
            $this->tripRepo->addPassengerToTrip($trip->id, $user->id, TripPassenger::STATUS_REQUESTED, $pickupData);
        } elseif ($existingPassenger->status === TripPassenger::STATUS_CANCELLED) {
            $this->tripRepo->updatePassengerStatus($trip->id, $user->id, TripPassenger::STATUS_REQUESTED, $pickupData);
        }

        $trip->load(['passengers', 'driver', 'state']);
        broadcast(new PassengerJoinRequested($trip, $user, $data));

        return $this->formatTripResponse($trip);
    }

    private function createRequestedTrip(array $data, User $user, array $pickupData): array
    {
        $trip = $this->tripRepo->create(array_merge($data, ['state_id' => State::REQUESTED]));
        $this->tripRepo->addPassengerToTrip($trip->id, $user->id, TripPassenger::STATUS_REQUESTED, $pickupData);

        $trip->load(['passengers', 'driver', 'state']);
        $this->broadcastToEligibleDrivers($trip);

        return $this->formatTripResponse($trip);
    }

    /**
     * A request nobody can take is not an error: it stays REQUESTED and the expiry command retries it.
     */
    private function broadcastToEligibleDrivers(Trip $trip): void
    {
        foreach ($this->locationService->getEligibleDriverIds() as $driverId) {
            try {
                broadcast(new NewTripRequest($trip, $driverId));
            } catch (Throwable $throwable) {
                Log::error('Error broadcasting NewTripRequest', [
                    'trip_id' => $trip->id,
                    'driver_id' => $driverId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }
    }

    // Reports use this value, so it is never taken from the client.
    private function calculateTripDistanceKm(array $data): float
    {
        return round(GeoHelper::calculateDistanceKm(
            (float) $data['origin_lat'],
            (float) $data['origin_lng'],
            (float) $data['destination_lat'],
            (float) $data['destination_lng']
        ), 2);
    }

    public function acceptTripById(int $tripId, User $driver, ?int $passengerId = null)
    {
        return DB::transaction(function () use ($tripId, $driver, $passengerId) {
            $trip = $this->tripRepo->findLocked($tripId);

            if ($trip->state_id !== State::REQUESTED) {
                throw new DomainException('El viaje ya no está disponible para aceptar.', DomainException::CONFLICT);
            }

            if ($trip->driver_id !== null && $trip->driver_id !== $driver->id) {
                throw new DomainException('El viaje ya fue tomado por otro conductor.', DomainException::CONFLICT);
            }

            $driverVehicleId = $this->assignmentRepo->getActiveAssignmentByUserId($driver->id)?->vehicle_id;
            if ($this->locationService->isVehicleInActiveEvent($driverVehicleId)) {
                throw new DomainException(self::VEHICLE_IN_EVENT_MESSAGE, DomainException::CONFLICT);
            }

            if ($trip->driver_id === null) {
                $this->tripRepo->update($trip, [
                    'driver_id' => $driver->id,
                    'vehicle_id' => $driverVehicleId,
                    'state_id' => State::ACCEPTED,
                    'accepted_at' => now(),
                ]);
            }
            
            if ($passengerId) {
                $passenger = $this->tripRepo->getPassengerInTrip($tripId, $passengerId);
                if (!$passenger || $passenger->status !== TripPassenger::STATUS_REQUESTED) {
                    throw new DomainException('La solicitud del pasajero ya no es válida.', DomainException::BAD_REQUEST);
                }
                $this->tripRepo->updatePassengerStatus($tripId, $passengerId, TripPassenger::STATUS_ACCEPTED);
            } else {
                $accepted = $this->tripRepo->updateAllPassengersStatus($tripId, TripPassenger::STATUS_REQUESTED, TripPassenger::STATUS_ACCEPTED);
                if ($accepted === 0) {
                    throw new DomainException('El viaje no tiene solicitudes pendientes.', DomainException::CONFLICT);
                }
            }

            $trip->load(['passengers', 'driver', 'state']);

            broadcast(new TripTaken($trip));
            broadcast(new TripAccepted($trip));

            // Notify passengers
            foreach ($trip->passengers as $passengerItem) {
                SendPushNotificationJob::dispatch(
                    $passengerItem->id,
                    "Viaje Aceptado",
                    "El conductor {$driver->name} ha aceptado tu viaje."
                );
            }

            return $this->formatTripResponse($trip);
        });
    }

    public function acceptPassengerInTrip(int $tripId, User $driver, int $passengerId)
    {
        return DB::transaction(function () use ($tripId, $driver, $passengerId) {
            $trip = $this->tripRepo->findLocked($tripId);

            if ($trip->driver_id !== $driver->id) {
                throw new DomainException('No autorizado para gestionar este viaje.', DomainException::FORBIDDEN);
            }

            if (!in_array($trip->state_id, [State::ACCEPTED, State::STARTED])) {
                throw new DomainException('El viaje no está activo.', DomainException::BAD_REQUEST);
            }

            $existingPassenger = $this->tripRepo->getPassengerInTrip($tripId, $passengerId);
            if (!$existingPassenger || $existingPassenger->status !== TripPassenger::STATUS_REQUESTED) {
                throw new DomainException('La solicitud del pasajero ya no es válida.', DomainException::BAD_REQUEST);
            }

            // Validar capacidad usando el repositorio correspondiente
            $driverAssignment = $this->assignmentRepo->getActiveAssignmentByUserId($driver->id);
                
            if (!$driverAssignment || !$driverAssignment->vehicle) {
                throw new DomainException('No tienes un vehículo asignado activo.', DomainException::BAD_REQUEST);
            }

            $capacity = $driverAssignment->vehicle->capacity;
            $activePassengers = $this->tripRepo->getActivePassengersCount($tripId);
            $newPassengersCount = $existingPassenger->passengers_count ?? 1;

            if (($activePassengers + $newPassengersCount) > $capacity) {
                throw new DomainException('Capacidad máxima del vehículo excedida.', DomainException::BAD_REQUEST);
            }

            $this->tripRepo->updatePassengerStatus($tripId, $passengerId, TripPassenger::STATUS_ACCEPTED);

            $trip->load(['passengers', 'driver', 'state']);

            // Notificar solo al pasajero que fue aceptado
            broadcast(new TripAccepted($trip, $passengerId));
            
            SendPushNotificationJob::dispatch(
                $passengerId,
                "Viaje Aceptado",
                "El conductor {$driver->name} ha aceptado tu viaje."
            );

            return $this->formatTripResponse($trip);
        });
    }

    public function startTrip(int $tripId, User $user)
    {
        return DB::transaction(function () use ($tripId, $user) {
            $trip = $this->tripRepo->findLocked($tripId);
            
            if ($trip->driver_id !== $user->id) {
                throw new DomainException('No autorizado para iniciar este viaje.', DomainException::FORBIDDEN);
            }

            if ($trip->state_id === State::STARTED) {
                $trip->load(['passengers', 'driver', 'state']);
                return $this->formatTripResponse($trip);
            }

            if ($trip->state_id !== State::ACCEPTED) {
                throw new DomainException('Solo se puede iniciar un viaje aceptado.', DomainException::BAD_REQUEST);
            }

            $trip = $this->tripRepo->update($trip, [
                'state_id' => State::STARTED,
                'started_at' => now(),
            ]);

            // Auto-board all accepted passengers to avoid skipping the boarding phase
            $this->tripRepo->updateAllPassengersStatus($tripId, TripPassenger::STATUS_ACCEPTED, TripPassenger::STATUS_BOARDED);

            $trip->load(['passengers', 'driver', 'state']);
            broadcast(new TripStarted($trip));

            // Notify passengers
            foreach ($trip->passengers as $passengerItem) {
                SendPushNotificationJob::dispatch(
                    $passengerItem->id,
                    "Viaje Iniciado",
                    "El conductor ha iniciado la ruta hacia el destino."
                );
            }

            return $this->formatTripResponse($trip);
        });
    }
    
    public function boardPassenger(int $tripId, int $passengerId, User $driver)
    {
        return DB::transaction(function () use ($tripId, $passengerId, $driver) {
            $trip = $this->tripRepo->findLocked($tripId);
            
            if ($trip->driver_id !== $driver->id) {
                throw new DomainException('No autorizado.', DomainException::FORBIDDEN);
            }

            if ($trip->state_id !== State::STARTED) {
                throw new DomainException('El viaje debe estar iniciado para abordar pasajeros.', DomainException::BAD_REQUEST);
            }

            $passenger = $this->tripRepo->getPassengerInTrip($trip->id, $passengerId);
            if (!$passenger || $passenger->status !== TripPassenger::STATUS_ACCEPTED) {
                throw new DomainException('El pasajero no tiene una solicitud aceptada para abordar.', DomainException::BAD_REQUEST);
            }
            
            $this->tripRepo->updatePassengerStatus($trip->id, $passengerId, TripPassenger::STATUS_BOARDED);
                
            $trip->load(['passengers', 'driver', 'state']);
            broadcast(new PassengerBoarded($trip, $passengerId));

            return $this->formatTripResponse($trip);
        });
    }

    public function dropOffPassenger(int $tripId, int $passengerId, User $driver)
    {
        return DB::transaction(function () use ($tripId, $passengerId, $driver) {
            $trip = $this->tripRepo->findLocked($tripId);
            
            if ($trip->driver_id !== $driver->id) {
                throw new DomainException('No autorizado.', DomainException::FORBIDDEN);
            }

            if ($trip->state_id !== State::STARTED) {
                throw new DomainException('El viaje debe estar iniciado para bajar pasajeros.', DomainException::BAD_REQUEST);
            }

            $passenger = $this->tripRepo->getPassengerInTrip($trip->id, $passengerId);
            if (!$passenger || $passenger->status !== TripPassenger::STATUS_BOARDED) {
                throw new DomainException('El pasajero no está abordo en este viaje.', DomainException::BAD_REQUEST);
            }
            
            $this->tripRepo->updatePassengerStatus($trip->id, $passengerId, TripPassenger::STATUS_DROPPED_OFF);
                
            $trip->load(['passengers', 'driver', 'state']);
            broadcast(new PassengerDroppedOff($trip, $passengerId));

            return $this->formatTripResponse($trip);
        });
    }

    public function cancelPassenger(int $tripId, int $passengerId, User $driver)
    {
        return DB::transaction(function () use ($tripId, $passengerId, $driver) {
            $trip = $this->tripRepo->findLocked($tripId);

            if ($trip->driver_id !== $driver->id) {
                throw new DomainException('No autorizado para cancelar este pasajero.', DomainException::FORBIDDEN);
            }

            if (!in_array($trip->state_id, [State::ACCEPTED, State::STARTED], true)) {
                throw new DomainException('El viaje no permite cancelar pasajeros.', DomainException::BAD_REQUEST);
            }

            $passenger = $this->tripRepo->getPassengerInTrip($trip->id, $passengerId);
            if (!$passenger || !in_array($passenger->status, [TripPassenger::STATUS_REQUESTED, TripPassenger::STATUS_ACCEPTED], true)) {
                throw new DomainException('El pasajero no tiene una solicitud cancelable.', DomainException::BAD_REQUEST);
            }

            $this->removePassenger($trip, $passengerId);

            SendPushNotificationJob::dispatch($passengerId, "Viaje Cancelado", "El conductor ha cancelado tu asignación en este viaje.");

            $trip->load(['passengers', 'driver', 'state']);
            return $this->formatTripResponse($trip);
        });
    }

    public function rejectPassenger(int $tripId, int $passengerId, User $driver)
    {
        return DB::transaction(function () use ($tripId, $passengerId, $driver) {
            $trip = $this->tripRepo->findLocked($tripId);

            if ($trip->driver_id !== $driver->id) {
                throw new DomainException('No autorizado para rechazar a este pasajero.', DomainException::FORBIDDEN);
            }

            if (!in_array($trip->state_id, [State::ACCEPTED, State::STARTED], true)) {
                throw new DomainException('El viaje no permite rechazar pasajeros.', DomainException::BAD_REQUEST);
            }

            $passenger = $this->tripRepo->getPassengerInTrip($tripId, $passengerId);
            if (!$passenger || $passenger->status !== TripPassenger::STATUS_REQUESTED) {
                throw new DomainException('La solicitud del pasajero ya no es válida.', DomainException::BAD_REQUEST);
            }

            // No push here on purpose: the passenger was never accepted, so a rejection is not news to them.
            // Their app re-searches silently on the auto_retry reason.
            $this->removePassenger($trip, $passengerId, self::AUTO_RETRY_REASON);

            $trip->load(['passengers', 'driver', 'state']);
            return $this->formatTripResponse($trip);
        });
    }

    /**
     * Single path for every way a passenger leaves a trip (driver cancel, driver reject, passenger cancel),
     * so the trip is cancelled whenever nobody active is left and the driver is freed.
     *
     * @return bool true when the trip itself was cancelled
     */
    private function removePassenger(Trip $trip, int $passengerId, ?string $retryReason = null, bool $cancelledByPassenger = false): bool
    {
        $this->tripRepo->updatePassengerStatus($trip->id, $passengerId, TripPassenger::STATUS_CANCELLED);

        if ($trip->driver_id) {
            broadcast(new PassengerCancelledTrip($trip, $passengerId, $retryReason, !$cancelledByPassenger));
        }

        if ($this->tripRepo->getActivePassengersCount($trip->id) > 0) {
            return false;
        }

        $this->tripRepo->update($trip, ['state_id' => State::CANCELLED]);
        $trip->load(['passengers', 'driver', 'state']);
        broadcast(new TripCancelled($trip, [$passengerId]));

        return true;
    }

    public function finishTrip(int $tripId, User $user)
    {
        return DB::transaction(function () use ($tripId, $user) {
            $trip = $this->tripRepo->findLocked($tripId);
            
            if ($trip->driver_id !== $user->id) {
                throw new DomainException('No autorizado para finalizar este viaje.', DomainException::FORBIDDEN);
            }

            if ($trip->state_id !== State::STARTED) {
                throw new DomainException('Solo se puede finalizar un viaje iniciado.', DomainException::BAD_REQUEST);
            }

            $trip = $this->tripRepo->update($trip, [
                'state_id' => State::FINISHED,
                'finished_at' => now(),
            ]);
            
            // Drop off boarded passengers
            $this->tripRepo->updateAllPassengersStatus($trip->id, TripPassenger::STATUS_BOARDED, TripPassenger::STATUS_DROPPED_OFF);
            
            // Cancel any remaining requested/accepted passengers who never boarded
            $this->tripRepo->updateAllPassengersStatus($trip->id, TripPassenger::STATUS_REQUESTED, TripPassenger::STATUS_CANCELLED);
            $this->tripRepo->updateAllPassengersStatus($trip->id, TripPassenger::STATUS_ACCEPTED, TripPassenger::STATUS_CANCELLED);

            $trip->load(['passengers', 'driver', 'state']);
            broadcast(new TripFinished($trip));

            foreach ($trip->passengers as $passengerItem) {
                if ($passengerItem->pivot && $passengerItem->pivot->status === TripPassenger::STATUS_DROPPED_OFF) {
                    SendPushNotificationJob::dispatch(
                        $passengerItem->id,
                        "Viaje Finalizado",
                        "Has llegado a tu destino. ¡Gracias por usar Carritos!"
                    );
                }
            }

            return $this->formatTripResponse($trip);
        });
    }

    public function cancelTrip(int $tripId, User $user, ?string $reason = null)
    {
        return DB::transaction(function () use ($tripId, $user, $reason) {
            $trip = $this->tripRepo->findLocked($tripId);

            if ($trip->state_id === State::FINISHED || $trip->state_id === State::CANCELLED) {
                return $this->formatTripResponse($trip);
            }

            $roleName = $user->loadMissing('rol')->rol->rol_name;

            if ($roleName === 'pasajero') {
                $this->cancelAsPassenger($trip, $user);
            } elseif ($roleName === 'conductor') {
                $this->cancelAsDriver($trip, $user, $reason);
            } else {
                throw new DomainException('No autorizado para cancelar este viaje.', DomainException::FORBIDDEN);
            }

            $trip->load(['passengers', 'driver', 'state']);
            return $this->formatTripResponse($trip);
        });
    }

    private function cancelAsPassenger(Trip $trip, User $user): void
    {
        $passenger = $this->tripRepo->getPassengerInTrip($trip->id, $user->id);
        if (!$passenger || !in_array($passenger->status, TripPassenger::ACTIVE_STATUSES, true)) {
            throw new DomainException('No perteneces a un viaje activo con este identificador.', DomainException::FORBIDDEN);
        }

        $tripWasCancelled = $this->removePassenger($trip, $user->id, cancelledByPassenger: true);

        if ($trip->driver_id) {
            SendPushNotificationJob::dispatch(
                $trip->driver_id,
                $tripWasCancelled ? "Viaje Cancelado" : "Pasajero Canceló",
                "Un pasajero ha cancelado su solicitud."
            );
        }
    }

    private function cancelAsDriver(Trip $trip, User $user, ?string $reason): void
    {
        if ($trip->driver_id !== $user->id) {
            throw new DomainException('No autorizado para cancelar este viaje.', DomainException::FORBIDDEN);
        }

        if (!in_array($trip->state_id, [State::ACCEPTED, State::STARTED], true)) {
            throw new DomainException('El viaje no permite cancelación en este estado.', DomainException::BAD_REQUEST);
        }

        if (empty($reason)) {
            throw new DomainException('El motivo de cancelación es obligatorio para el conductor.', DomainException::BAD_REQUEST);
        }

        $this->tripRepo->update($trip, ['state_id' => State::CANCELLED, 'cancel_reason' => $reason]);

        $pendingPassengerIds = [];
        foreach ($trip->passengers as $passengerItem) {
            if (in_array($passengerItem->pivot->status ?? null, [TripPassenger::STATUS_REQUESTED, TripPassenger::STATUS_ACCEPTED], true)) {
                $pendingPassengerIds[] = $passengerItem->id;
                broadcast(new PassengerCancelledTrip($trip, $passengerItem->id, self::AUTO_RETRY_REASON));
            }
        }

        $this->tripRepo->cancelAllPassengers($trip->id);

        $trip->load(['passengers', 'driver', 'state']);
        broadcast(new TripCancelled($trip, $pendingPassengerIds));

        foreach ($trip->passengers as $passengerItem) {
            SendPushNotificationJob::dispatch($passengerItem->id, "Viaje Cancelado", "El conductor ha cancelado el viaje.");
        }
    }

    private function formatTripResponse(Trip $trip): array
    {
        $driverLocation = null;
        if ($trip->driver_id) {
            $driverLocation = $this->tripRepo->getDriverLocation($trip->driver_id);
        }

        return [
            'id' => $trip->id,
            'origin_lat' => $trip->origin_lat,
            'origin_lng' => $trip->origin_lng,
            'origin_address' => $trip->origin_address,
            'destination_lat' => $trip->destination_lat,
            'destination_lng' => $trip->destination_lng,
            'destination_address' => $trip->destination_address,
            'distance' => $trip->distance,
            'passengers_count' => $trip->passengers_count,
            'request_attempt' => $trip->request_attempt,
            'cancel_reason' => $trip->cancel_reason,
            'state_id' => $trip->state_id,
            'state' => $trip->state ? [
                'id' => $trip->state->id,
                'name' => $trip->state->state_name
            ] : null,
            'passengers' => $trip->passengers->map(function ($passenger) {
                return [
                    'id' => $passenger->id,
                    'name' => $passenger->name,
                    'phone' => $passenger->phone,
                    'status' => $passenger->pivot->status ?? 'requested',
                    'pickup_lat' => $passenger->pivot->pickup_lat ?? null,
                    'pickup_lng' => $passenger->pivot->pickup_lng ?? null,
                    'pickup_address' => $passenger->pivot->pickup_address ?? null,
                    'passengers_count' => $passenger->pivot->passengers_count ?? 1,
                ];
            })->toArray(),
            'driver' => $trip->driver ? [
                'id' => $trip->driver->id,
                'name' => $trip->driver->name,
                'phone' => $trip->driver->phone,
                'rating' => $trip->driver->ratingProfile->score ?? 5.0,
                'score' => $trip->driver->ratingProfile->score ?? 5.0,
                'rating_count' => $trip->driver->ratingProfile->rating_count ?? 0,
                'latitude' => $driverLocation['latitude'] ?? null,
                'longitude' => $driverLocation['longitude'] ?? null,
                'last_update' => $driverLocation['updated_at'] ?? null,
                'location' => $driverLocation,
            ] : null,
        ];
    }

    public function getTripHistory(User $user, int $perPage = 15)
    {
        if (!$user->relationLoaded('rol')) {
            $user->load('rol');
        }

        $perPage = max(1, min($perPage, 50));
        $trips = $user->rol?->rol_name === 'conductor'
            ? $this->tripRepo->getByDriver($user->id, $perPage)
            : $this->tripRepo->getByPassenger($user->id, $perPage);

        $trips->getCollection()->load(['driver', 'state']);

        $trips->getCollection()->load([
            'ratings' => function ($query) use ($user) {
                $query->where('emitter_id', $user->id);
            }
        ]);

        $trips->getCollection()->transform(function ($trip) {
            $myRating = $trip->ratings->first();
            return [
                'id' => $trip->id,
                'origin_address' => $trip->origin_address,
                'destination_address' => $trip->destination_address,
                'state' => $trip->state ? $trip->state->state_name : 'Unknown',
                'created_at' => $trip->created_at,
                'driver' => $trip->driver ? ['name' => $trip->driver->name] : null,
                'my_rating' => $myRating ? [
                    'rating' => $myRating->rating,
                    'comment' => $myRating->comment
                ] : null
            ];
        });

        return $trips;
    }

    public function getCurrentActiveTrip(User $user)
    {
        $trip = $this->tripRepo->getCurrentActiveTripForUser($user->id);
        
        if ($trip) {
            $trip->load(['passengers', 'driver', 'state']);
            return $this->formatTripResponse($trip);
        }

        return null;
    }
}
