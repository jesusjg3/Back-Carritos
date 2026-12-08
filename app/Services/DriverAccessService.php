<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Rol;
use App\Models\Shift;
use App\Models\User;
use App\Repositories\AssignmentRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The single rule for "can this account operate". Login enforces it with the shift window; the
 * per-request middleware and trip dispatch use the flags only, because kicking a driver out in the
 * middle of a trip just because the shift ended would be worse than letting the trip finish.
 */
class DriverAccessService
{
    public const CODE_ACCOUNT_INACTIVE = 'ACCOUNT_INACTIVE';
    public const CODE_ASSIGNMENT_INACTIVE = 'ASSIGNMENT_INACTIVE';

    public const MESSAGE_ACCOUNT_INACTIVE = 'Su cuenta ha sido desactivada.';
    public const MESSAGE_NO_ASSIGNMENT = 'No tienes un perfil de conductor asignado.';
    public const MESSAGE_NO_SHIFT = 'No tienes un horario asignado.';
    public const MESSAGE_SHIFT_INACTIVE = 'Tu horario asignado se encuentra inactivo.';
    public const MESSAGE_VEHICLE_INACTIVE = 'Tu vehículo asignado se encuentra inactivo.';
    public const MESSAGE_OUTSIDE_SHIFT = 'No te encuentras dentro de tu horario asignado.';

    private const VEHICLE_STATUS_INACTIVE = 'inactive';
    private const ACCESS_CACHE_TTL_SECONDS = 5;
    private const ACCESS_CACHE_ALLOWED = false;

    public function __construct(protected AssignmentRepository $assignmentRepository)
    {
    }

    /**
     * @return array{code: string, message: string}|null null when the account may operate
     */
    public function denialFor(User $user, ?Assignment $assignment, bool $enforceShiftWindow): ?array
    {
        if (!$user->is_active) {
            return $this->denial(self::CODE_ACCOUNT_INACTIVE, self::MESSAGE_ACCOUNT_INACTIVE);
        }

        if ($user->rol?->rol_name !== Rol::DRIVER) {
            return null;
        }

        return $this->assignmentDenial($assignment, $enforceShiftWindow);
    }

    /**
     * Per-request check, cached a few seconds because it runs on every driver call (location pings
     * included). Whoever changes the underlying data must call forget().
     */
    public function cachedDenialFor(User $user): ?array
    {
        $cached = Cache::remember(
            self::accessCacheKey($user->id),
            self::ACCESS_CACHE_TTL_SECONDS,
            fn () => $this->denialFor($user, $this->assignmentRepository->getActiveAssignmentByUserId($user->id), false)
                ?? self::ACCESS_CACHE_ALLOWED
        );

        return $cached === self::ACCESS_CACHE_ALLOWED ? null : $cached;
    }

    public function forget(int $userId): void
    {
        Cache::forget(self::accessCacheKey($userId));
    }

    public static function accessCacheKey(int $userId): string
    {
        return "driver.access.{$userId}";
    }

    private function assignmentDenial(?Assignment $assignment, bool $enforceShiftWindow): ?array
    {
        if (!$assignment) {
            return $this->denial(self::CODE_ASSIGNMENT_INACTIVE, self::MESSAGE_NO_ASSIGNMENT);
        }

        if (!$assignment->shift) {
            return $this->denial(self::CODE_ASSIGNMENT_INACTIVE, self::MESSAGE_NO_SHIFT);
        }

        if (!$assignment->shift->is_active) {
            return $this->denial(self::CODE_ASSIGNMENT_INACTIVE, self::MESSAGE_SHIFT_INACTIVE);
        }

        if ($assignment->vehicle && $assignment->vehicle->status === self::VEHICLE_STATUS_INACTIVE) {
            return $this->denial(self::CODE_ASSIGNMENT_INACTIVE, self::MESSAGE_VEHICLE_INACTIVE);
        }

        // An active event lets the driver operate outside the shift hours.
        $outsideShift = $enforceShiftWindow
            && $assignment->events->isEmpty()
            && !$this->isWithinShiftWindow($assignment->shift);

        return $outsideShift ? $this->denial(self::CODE_ASSIGNMENT_INACTIVE, self::MESSAGE_OUTSIDE_SHIFT) : null;
    }

    private function isWithinShiftWindow(Shift $shift): bool
    {
        $now = Carbon::now();
        $startTime = Carbon::parse($shift->start_time);
        $endTime = Carbon::parse($shift->end_time);

        if ($endTime->lessThan($startTime)) {
            // Shift spans across midnight
            return $now->between($startTime, $now->copy()->endOfDay())
                || $now->between($now->copy()->startOfDay(), $endTime);
        }

        return $now->between($startTime, $endTime);
    }

    private function denial(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
