<?php

namespace App\Services;

use App\Events\SessionRevoked;
use App\Exceptions\DomainException;
use App\Models\Rol;
use App\Models\User;
use App\Repositories\AssignmentRepository;
use App\Repositories\TripRepository;
use App\Repositories\UserRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

class SessionRevocationService
{
    public const TRIP_IN_PROGRESS_MESSAGE = 'No se puede desactivar: tiene un viaje en curso.';

    public function __construct(
        protected DriverAccessService $driverAccess,
        protected LocationService $locationService,
        protected AssignmentRepository $assignmentRepository,
        protected TripRepository $tripRepository,
        protected UserRepository $userRepository
    ) {
    }

    public function assertNoTripInProgress(int $userId): void
    {
        if ($this->tripRepository->getCurrentActiveTripForUser($userId)) {
            throw new DomainException(self::TRIP_IN_PROGRESS_MESSAGE, DomainException::CONFLICT);
        }
    }

    /**
     * A shift or vehicle shared by several drivers cannot be switched off while any of them is on a trip:
     * their next request would be rejected in the middle of the ride. The admin gets the count so they can
     * warn the drivers and retry once the trips end.
     */
    public function assertNoDriversOnTrip(array $driverIds, string $subjectLabel): void
    {
        $driversOnTripCount = count(array_filter(
            $driverIds,
            fn (int $driverId) => (bool) $this->tripRepository->getActiveTripForDriver($driverId)
        ));

        if ($driversOnTripCount > 0) {
            throw new DomainException(
                "No se puede desactivar {$subjectLabel}: {$driversOnTripCount} conductor(es) con viaje en curso. Avísales que terminen e inténtalo de nuevo.",
                DomainException::CONFLICT
            );
        }
    }

    /**
     * Closes the live session of a user (any role) and takes a driver off the map.
     */
    public function revokeUser(User $user, string $code, string $message): void
    {
        $this->driverAccess->forget($user->id);

        if ($user->rol?->rol_name === Rol::DRIVER) {
            $this->locationService->setDriverOffline($user->id);
        }

        try {
            broadcast(new SessionRevoked($user->id, $code, $message));
        } catch (Throwable $throwable) {
            Log::error('Error broadcasting SessionRevoked', ['user_id' => $user->id, 'error' => $throwable->getMessage()]);
        }
    }

    /**
     * Re-evaluates the shared access rule for drivers whose assignment, shift, vehicle or event changed
     * and revokes those that no longer pass. Drivers in the middle of a trip are left alone: the next
     * request after the trip is the one that will be rejected.
     */
    public function revokeDriversNoLongerAllowed(array $userIds, bool $enforceShiftWindow): void
    {
        foreach ($this->userRepository->findManyWithRole(array_unique($userIds)) as $driver) {
            $this->driverAccess->forget($driver->id);

            if ($driver->rol?->rol_name !== Rol::DRIVER || $this->tripRepository->getActiveTripForDriver($driver->id)) {
                continue;
            }

            $assignment = $this->assignmentRepository->getActiveAssignmentByUserId($driver->id);
            $denial = $this->driverAccess->denialFor($driver, $assignment, $enforceShiftWindow);

            if ($denial) {
                $this->revokeUser($driver, $denial['code'], $denial['message']);
            }
        }
    }
}
