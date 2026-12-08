<?php

namespace App\Services;

use App\Exceptions\DomainException;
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
        protected VehicleRepository $vehicleRepository,
        protected SessionRevocationService $sessionRevocation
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
        $assignment = $this->assignmentRepository->create($assignmentData);
        LocationService::forgetActiveEventVehicleIds();
        return $assignment;
    }

    public function updateAssignment(int $assignmentId, array $assignmentData)
    {
        $before = $this->assignmentRepository->find($assignmentId);
        $isDeactivating = $before->is_active && array_key_exists('is_active', $assignmentData) && !$assignmentData['is_active'];
        if ($isDeactivating) {
            $this->sessionRevocation->assertNoTripInProgress($before->user_id);
        }

        $updated = $this->assignmentRepository->update($assignmentId, $assignmentData);
        $this->afterAssignmentChanged([$before->user_id, $updated->user_id]);
        return $updated;
    }

    public function deleteAssignment(int $assignmentId)
    {
        $assignment = $this->assignmentRepository->find($assignmentId);
        if ($assignment->is_active) {
            $this->sessionRevocation->assertNoTripInProgress($assignment->user_id);
        }

        $deleted = $this->assignmentRepository->delete($assignmentId);
        $this->afterAssignmentChanged([$assignment->user_id]);
        return $deleted;
    }

    private function afterAssignmentChanged(array $userIds): void
    {
        LocationService::forgetActiveEventVehicleIds();
        $this->sessionRevocation->revokeDriversNoLongerAllowed($userIds, false);
    }

    public function toggleStatus(int $assignmentId)
    {
        $assignment = $this->assignmentRepository->find($assignmentId);

        // Reactivating must pass the same checks as creating: the vehicle or driver may have been taken meanwhile.
        if (!$assignment->is_active) {
            if (!$assignment->shift_id || !$assignment->vehicle_id) {
                throw new DomainException('La asignación no tiene horario o vehículo para activarse.', DomainException::UNPROCESSABLE);
            }

            $this->validateAssignmentAvailability([
                'user_id' => $assignment->user_id,
                'shift_id' => $assignment->shift_id,
                'vehicle_id' => $assignment->vehicle_id,
            ], $assignmentId);
        }

        if ($assignment->is_active) {
            $this->sessionRevocation->assertNoTripInProgress($assignment->user_id);
        }

        $toggledAssignment = $this->assignmentRepository->toggleStatus($assignmentId);
        $this->afterAssignmentChanged([$assignment->user_id]);
        return $toggledAssignment;
    }

    /**
     * Valida la disponibilidad de conductor, turno y vehículo para una asignación.
     * Utiliza repositorios especializados para aislar por completo la lógica de negocio del acceso a datos.
     */
    public function validateAssignmentAvailability(array $assignmentData, ?int $ignoreAssignmentId = null): void
    {
        $driverUser = $this->userRepository->find($assignmentData['user_id']);
        if ($driverUser->rol?->rol_name !== 'conductor' || !$driverUser->is_active) {
            throw new DomainException('Solo se pueden asignar conductores activos.', DomainException::UNPROCESSABLE);
        }

        $workShift = $this->shiftRepository->find($assignmentData['shift_id']);
        if (!$workShift->is_active || $workShift->trashed()) {
            throw new DomainException('El horario seleccionado está inactivo.', DomainException::UNPROCESSABLE);
        }

        $assignedVehicle = $this->vehicleRepository->find($assignmentData['vehicle_id']);
        if (!in_array($assignedVehicle->status, ['active', 'maintenance'], true) || $assignedVehicle->trashed()) {
            throw new DomainException('El vehículo seleccionado no está disponible.', DomainException::UNPROCESSABLE);
        }

        if ($this->assignmentRepository->userHasActiveAssignment($driverUser->id, $ignoreAssignmentId)) {
            throw new DomainException('El conductor ya tiene una asignación activa.', DomainException::UNPROCESSABLE);
        }

        if ($this->assignmentRepository->isVehicleAssigned($assignedVehicle->id, $ignoreAssignmentId)) {
            throw new DomainException('El vehículo ya tiene una asignación activa.', DomainException::UNPROCESSABLE);
        }
    }
}
