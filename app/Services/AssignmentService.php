<?php

namespace App\Services;

use App\Repositories\AssignmentRepository;
use App\Repositories\ShiftRepository;
use App\Repositories\UserRepository;
use App\Repositories\VehicleRepository;

class AssignmentService
{
    public function __construct(
        protected AssignmentRepository $assignmentRepository,
        protected UserRepository $userRepository,
        protected ShiftRepository $shiftRepository,
        protected VehicleRepository $vehicleRepository
    ) {}

    public function getAllAssignments(?string $search = null, int $perPage = 10, ?string $status = null)
    {
        return $this->assignmentRepository->all($search, $perPage, $status);
    }

    public function getAssignmentById(int $assignmentId)
    {
        return $this->assignmentRepository->find($assignmentId);
    }

    public function createAssignment(array $assignmentData)
    {
        return $this->assignmentRepository->create($assignmentData);
    }

    public function updateAssignment(int $assignmentId, array $assignmentData)
    {
        return $this->assignmentRepository->update($assignmentId, $assignmentData);
    }

    public function deleteAssignment(int $assignmentId)
    {
        return $this->assignmentRepository->delete($assignmentId);
    }

    public function toggleStatus(int $assignmentId)
    {
        return $this->assignmentRepository->toggleStatus($assignmentId);
    }

    /**
     * Valida la disponibilidad de conductor, turno y vehículo para una asignación.
     * Utiliza repositorios especializados para aislar por completo la lógica de negocio del acceso a datos.
     */
    public function validateAssignmentAvailability(array $assignmentData, ?int $ignoreAssignmentId = null): void
    {
        $driverUser = $this->userRepository->find($assignmentData['user_id']);
        if ($driverUser->rol?->rol_name !== 'conductor' || !$driverUser->is_active) {
            abort(422, 'Solo se pueden asignar conductores activos.');
        }

        $workShift = $this->shiftRepository->find($assignmentData['shift_id']);
        if (!$workShift->is_active || $workShift->trashed()) {
            abort(422, 'El horario seleccionado está inactivo.');
        }

        $assignedVehicle = $this->vehicleRepository->find($assignmentData['vehicle_id']);
        if (!in_array($assignedVehicle->status, ['active', 'maintenance'], true) || $assignedVehicle->trashed()) {
            abort(422, 'El vehículo seleccionado no está disponible.');
        }

        if ($this->assignmentRepository->isVehicleAssigned($assignedVehicle->id, $ignoreAssignmentId)) {
            abort(422, 'El vehículo ya tiene una asignación activa.');
        }
    }
}
