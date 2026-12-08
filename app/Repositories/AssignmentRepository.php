<?php

namespace App\Repositories;

use App\Models\Assignment;
use Illuminate\Pagination\LengthAwarePaginator;

class AssignmentRepository
{
    public function getActiveAssignmentByUserId(int $userId): ?Assignment
    {
        return Assignment::where('user_id', $userId)
            ->where('is_active', true)
            ->with(['vehicle', 'shift', 'events' => function ($eventsQuery) {
                $now = now();
                $eventsQuery->where('is_active', true)
                            ->where('start_date', '<=', $now)
                            ->where('end_date', '>=', $now);
            }])
            ->first();
    }
    
    /** Active assignments of the given drivers with what the access rule needs, in one query. */
    public function getActiveAssignmentsForUsers(array $userIds)
    {
        return Assignment::whereIn('user_id', $userIds)
            ->where('is_active', true)
            ->with(['user.rol', 'vehicle', 'shift'])
            ->get();
    }

    public function getActiveUserIdsByShiftId(int $shiftId): array
    {
        return Assignment::where('shift_id', $shiftId)->where('is_active', true)->pluck('user_id')->all();
    }

    public function getActiveUserIdsByVehicleId(int $vehicleId): array
    {
        return Assignment::where('vehicle_id', $vehicleId)->where('is_active', true)->pluck('user_id')->all();
    }

    public function getUserIdsByAssignmentIds(array $assignmentIds): array
    {
        return Assignment::withTrashed()->whereIn('id', $assignmentIds)->pluck('user_id')->all();
    }

    public function getActiveDriverIds(): array
    {
        return Assignment::where('is_active', true)->pluck('user_id')->all();
    }

    public function all(?string $search = null, int $perPage = 10, ?string $status = null): LengthAwarePaginator | array
    {
        $assignmentQuery = Assignment::withTrashed()->with([
            'user' => fn($userQuery) => $userQuery->select('id', 'name', 'email')->withTrashed(),
            'shift' => fn($shiftQuery) => $shiftQuery->select('id', 'name', 'start_time', 'end_time')->withTrashed(),
            'vehicle' => fn($vehicleQuery) => $vehicleQuery->select('id', 'brand', 'model', 'plate')->withTrashed()
        ]);

        if ($search) {
            $assignmentQuery->whereHas('user', function ($userQuery) use ($search) {
                $userQuery->where('name', 'ilike', '%' . $search . '%');
            });
        }

        if ($status !== null) {
            if ($status === 'active') {
                $assignmentQuery->where('is_active', true)->whereNull('deleted_at');
            } elseif ($status === 'deleted') {
                $assignmentQuery->whereNotNull('deleted_at');
            } elseif ($status === 'inactive') {
                $assignmentQuery->where('is_active', false)->whereNull('deleted_at');
            }
        }

        $baseCountQuery = Assignment::withTrashed();

        $counts = (clone $baseCountQuery)->selectRaw('
            COUNT(*) as total_registrados,
            COUNT(CASE WHEN is_active = false AND deleted_at IS NULL THEN 1 END) as total_inactivos,
            COUNT(CASE WHEN deleted_at IS NOT NULL THEN 1 END) as total_eliminados
        ')->first();

        $paginator = $assignmentQuery->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END ASC')
                                     ->orderBy('id', 'desc')
                                     ->paginate($perPage);
        $result = $paginator->toArray();
        $result['total_registrados'] = (int) ($counts->total_registrados ?? 0);
        $result['total_inactivos'] = (int) ($counts->total_inactivos ?? 0);
        $result['total_eliminados'] = (int) ($counts->total_eliminados ?? 0);

        return $result;
    }

    public function find(int $assignmentId): ?Assignment
    {
        return Assignment::withTrashed()->with([
            'user' => fn($userQuery) => $userQuery->select('id', 'name', 'email')->withTrashed(),
            'shift' => fn($shiftQuery) => $shiftQuery->select('id', 'name', 'start_time', 'end_time')->withTrashed(),
            'vehicle' => fn($vehicleQuery) => $vehicleQuery->select('id', 'brand', 'model', 'plate')->withTrashed()
        ])->findOrFail($assignmentId);
    }

    public function create(array $data): Assignment
    {
        return Assignment::create($data);
    }

    public function update(int $assignmentId, array $data): Assignment
    {
        $assignment = Assignment::withTrashed()->findOrFail($assignmentId);
        $assignment->update($data);
        return $assignment;
    }

    public function delete(int $assignmentId): bool
    {
        $assignment = Assignment::withTrashed()->findOrFail($assignmentId);
        return $assignment->delete();
    }

    public function toggleStatus(int $assignmentId): Assignment
    {
        $assignment = Assignment::withTrashed()->findOrFail($assignmentId);
        $assignment->is_active = !$assignment->is_active;
        $assignment->save();
        return $assignment;
    }

    public function userHasActiveAssignment(int $userId, ?int $ignoreAssignmentId = null): bool
    {
        return Assignment::where('user_id', $userId)
            ->where('is_active', true)
            ->when($ignoreAssignmentId, static fn ($queryBuilder) => $queryBuilder->where('id', '<>', $ignoreAssignmentId))
            ->exists();
    }

    public function isVehicleAssigned(int $vehicleId, ?int $ignoreAssignmentId = null): bool
    {
        return Assignment::query()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->when($ignoreAssignmentId, static fn ($queryBuilder) => $queryBuilder->where('id', '<>', $ignoreAssignmentId))
            ->where('vehicle_id', $vehicleId)
            ->exists();
    }
}
