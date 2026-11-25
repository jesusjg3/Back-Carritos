<?php

namespace App\Services;

use App\Events\DriverGlobalLocationUpdated;
use App\Events\DriverOffline;
use App\Events\TripLocationUpdated;
use App\Helpers\GeoHelper;
use App\Models\State;
use App\Repositories\AssignmentRepository;
use App\Repositories\DisconnectRequestRepository;
use App\Repositories\EventRepository;
use App\Repositories\TripRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class LocationService
{
    private const ACTIVE_DRIVER_IDS_KEY = 'drivers.live.ids';
    private const CACHE_TTL_MINUTES = 30;

    protected EventRepository $eventRepo;
    protected TripRepository $tripRepo;
    protected DisconnectRequestRepository $disconnectRequestRepository;
    protected AssignmentRepository $assignmentRepository;

    public function __construct(
        EventRepository $eventRepo,
        TripRepository $tripRepo,
        DisconnectRequestRepository $disconnectRequestRepository,
        AssignmentRepository $assignmentRepository
    ) {
        $this->eventRepo = $eventRepo;
        $this->tripRepo = $tripRepo;
        $this->disconnectRequestRepository = $disconnectRequestRepository;
        $this->assignmentRepository = $assignmentRepository;
    }

    /**
     * Calcula la distancia en kilómetros delegando en GeoHelper (principio DRY).
     */
    public function calculateDistanceKm(
        float $originLatitude,
        float $originLongitude,
        float $destinationLatitude,
        float $destinationLongitude
    ): float {
        return GeoHelper::calculateDistanceKm(
            $originLatitude,
            $originLongitude,
            $destinationLatitude,
            $destinationLongitude
        );
    }

    public function getActiveEventVehicleIds(): array
    {
        return Cache::remember('active_event_vehicles', 60, function () {
            return $this->eventRepo->getActiveEventVehicleIds();
        });
    }

    public function getDriverLocationKey(int $driverId): string
    {
        return "driver.location.{$driverId}";
    }

    public function getDriverOnlineKey(int $driverId): string
    {
        return "driver.online.{$driverId}";
    }

    public function getActiveDriverIds(): array
    {
        return Cache::get(self::ACTIVE_DRIVER_IDS_KEY, []);
    }

    public function rememberDriverId(int $driverId): void
    {
        $driverIds = $this->getActiveDriverIds();

        if (!in_array($driverId, $driverIds, true)) {
            $driverIds[] = $driverId;
            Cache::put(self::ACTIVE_DRIVER_IDS_KEY, $driverIds, now()->addMinutes(self::CACHE_TTL_MINUTES));
        }
    }

    public function forgetDriverId(int $driverId): void
    {
        $driverIds = $this->getActiveDriverIds();

        $driverIds = array_values(array_filter(
            $driverIds,
            static fn (int $currentDriverId) => $currentDriverId !== $driverId
        ));

        Cache::put(self::ACTIVE_DRIVER_IDS_KEY, $driverIds, now()->addMinutes(self::CACHE_TTL_MINUTES));
    }

    public function updateLocationAndBroadcast(int $driverId, string $driverName, array $data): ?array
    {
        if ($this->disconnectRequestRepository->hasPendingRequest($driverId)) {
            // Ignorar actualizaciones si el conductor tiene una solicitud de desconexión en trámite
            return null;
        }

        $assignment = $this->assignmentRepository->getActiveAssignmentByUserId($driverId);
        $vehicle = $assignment ? $assignment->vehicle : null;

        $payload = [
            'driver_id' => $driverId,
            'name' => $driverName,
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'updated_at' => now()->toIso8601String(),
            'vehicle' => $vehicle ? [
                'id' => $vehicle->id,
                'plate' => $vehicle->plate,
                'brand' => $vehicle->brand,
                'status' => $vehicle->status,
            ] : null,
        ];

        // Guardado ultrarrápido en RAM con Redis para acceso instantáneo
        Cache::put($this->getDriverLocationKey($driverId), $payload, now()->addMinutes(self::CACHE_TTL_MINUTES));
        Cache::put($this->getDriverOnlineKey($driverId), true, now()->addMinutes(self::CACHE_TTL_MINUTES));
        $this->rememberDriverId($driverId);

        // Validar si el vehículo está participando en un evento activo institucional
        $isInEvent = false;
        if ($vehicle) {
            $activeEventVehicleIds = $this->getActiveEventVehicleIds();
            $isInEvent = in_array($vehicle->id, $activeEventVehicleIds, true);
        }

        $isAvailable = !in_array($driverId, $this->tripRepo->getBusyDriverIds(), true);

        try {
            $vehicleStatus = $vehicle ? $vehicle->status : 'active';
            broadcast(new DriverGlobalLocationUpdated(
                $driverId,
                (float) $data['latitude'],
                (float) $data['longitude'],
                $vehicleStatus,
                $driverName,
                $payload['vehicle'],
                $isInEvent,
                $isAvailable
            ));
        } catch (Throwable $exceptionInstance) {
            Log::error('Error broadcasting DriverGlobalLocationUpdated: ' . $exceptionInstance->getMessage());
        }

        $this->broadcastToActiveTrip($driverId, (float) $data['latitude'], (float) $data['longitude']);

        return $payload;
    }

    public function setDriverOffline(int $driverId): void
    {
        Cache::forget($this->getDriverLocationKey($driverId));
        Cache::forget($this->getDriverOnlineKey($driverId));
        $this->forgetDriverId($driverId);

        try {
            broadcast(new DriverOffline($driverId));
        } catch (Throwable $exceptionInstance) {
            Log::error('Error broadcasting DriverOffline: ' . $exceptionInstance->getMessage());
        }
    }

    private function broadcastToActiveTrip(int $driverId, float $latitude, float $longitude): void
    {
        $activeTrip = $this->tripRepo->getActiveTripForDriver($driverId);

        if ($activeTrip) {
            $status = ($activeTrip->state_id === State::ACCEPTED) ? 'accepted' : 'started';
            try {
                broadcast(new TripLocationUpdated(
                    $activeTrip->id,
                    $driverId,
                    $latitude,
                    $longitude,
                    $status
                ));
            } catch (Throwable $exceptionInstance) {
                Log::error('Error broadcasting TripLocationUpdated: ' . $exceptionInstance->getMessage());
            }
        }
    }

    public function getNearbyDrivers(float $centerLatitude, float $centerLongitude, float $radiusKilometers): array
    {
        $activeDriverIds = $this->getActiveDriverIds();
        if (empty($activeDriverIds)) {
            return [];
        }

        $activeEventVehicleIds = $this->getActiveEventVehicleIds();
        $busyDriverIds = $this->tripRepo->getBusyDriverIds();

        // Optimización Redis: Carga por lote (MGET) de ubicaciones para evitar saturación de red con peticiones individuales
        $locationKeys = array_map(
            fn (int $driverIdentifier) => $this->getDriverLocationKey($driverIdentifier),
            $activeDriverIds
        );
        $cachedLocations = Cache::many($locationKeys);

        $nearbyDrivers = [];
        foreach ($activeDriverIds as $driverId) {
            if (in_array($driverId, $busyDriverIds, true)) {
                continue;
            }

            $cacheKey = $this->getDriverLocationKey($driverId);
            $location = $cachedLocations[$cacheKey] ?? null;

            if (!is_array($location)) {
                continue;
            }

            if (isset($location['vehicle']) && $location['vehicle']) {
                if ($location['vehicle']['status'] === 'maintenance') {
                    continue;
                }
                $vehicleId = $location['vehicle']['id'] ?? null;
                if ($vehicleId && in_array($vehicleId, $activeEventVehicleIds, true)) {
                    continue;
                }
            }

            $distance = GeoHelper::calculateDistanceKm(
                $centerLatitude,
                $centerLongitude,
                (float) $location['latitude'],
                (float) $location['longitude']
            );

            if ($distance > $radiusKilometers) {
                continue;
            }

            $nearbyDrivers[] = [
                'id' => $location['driver_id'],
                'name' => $location['name'],
                'lat' => (float) $location['latitude'],
                'lng' => (float) $location['longitude'],
                'distance_km' => round($distance, 3),
                'updated_at' => $location['updated_at'],
            ];
        }

        usort(
            $nearbyDrivers,
            static fn (array $leftDriver, array $rightDriver) => $leftDriver['distance_km'] <=> $rightDriver['distance_km']
        );

        return $nearbyDrivers;
    }

    public function getOnlineDrivers(bool $isAdmin): array
    {
        $activeDriverIds = $this->getActiveDriverIds();
        if (empty($activeDriverIds)) {
            return [];
        }

        $activeEventVehicleIds = $isAdmin ? [] : $this->getActiveEventVehicleIds();
        $pendingDriverIds = $isAdmin ? $this->disconnectRequestRepository->getPendingDriverIds() : [];

        // Optimización Redis: Batch retrieval simultáneo de ubicaciones y estados online
        $locationKeys = array_map(
            fn (int $driverIdentifier) => $this->getDriverLocationKey($driverIdentifier),
            $activeDriverIds
        );
        $onlineKeys = array_map(
            fn (int $driverIdentifier) => $this->getDriverOnlineKey($driverIdentifier),
            $activeDriverIds
        );

        $cachedLocations = Cache::many($locationKeys);
        $cachedOnlineStatuses = Cache::many($onlineKeys);

        $onlineDrivers = [];
        foreach ($activeDriverIds as $driverId) {
            $locationKey = $this->getDriverLocationKey($driverId);
            $onlineKey = $this->getDriverOnlineKey($driverId);

            $location = $cachedLocations[$locationKey] ?? null;
            $isOnline = (bool) ($cachedOnlineStatuses[$onlineKey] ?? false);

            if (is_array($location) && $isOnline) {
                if (!$isAdmin && isset($location['vehicle']) && $location['vehicle']) {
                    $vehicleId = $location['vehicle']['id'] ?? null;
                    if ($vehicleId && in_array($vehicleId, $activeEventVehicleIds, true)) {
                        continue;
                    }
                }

                $onlineDrivers[] = [
                    'id' => $location['driver_id'],
                    'name' => $location['name'],
                    'latitude' => (float) $location['latitude'],
                    'longitude' => (float) $location['longitude'],
                    'location_updated_at' => $location['updated_at'],
                    'is_online' => true,
                    'vehicle' => $location['vehicle'] ?? null,
                    'is_disconnect_pending' => in_array($driverId, $pendingDriverIds, true),
                ];
            }
        }

        return $onlineDrivers;
    }
}
