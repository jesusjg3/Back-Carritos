<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Models\Shift;
use App\Repositories\AssignmentRepository;
use App\Repositories\ShiftRepository;

class ShiftService
{
    protected ShiftRepository $shiftRepo;
    protected AssignmentRepository $assignmentRepo;
    protected SessionRevocationService $sessionRevocation;

    public function __construct(
        ShiftRepository $shiftRepo,
        AssignmentRepository $assignmentRepo,
        SessionRevocationService $sessionRevocation
    ) {
        $this->shiftRepo = $shiftRepo;
        $this->assignmentRepo = $assignmentRepo;
        $this->sessionRevocation = $sessionRevocation;
    }

    public function getAllShifts($search = null, $perPage = 10, $status = null)
    {
        return $this->shiftRepo->all($search, $perPage, $status);
    }

    public function getShiftById(int $id)
    {
        return $this->shiftRepo->find($id);
    }

    public function createShift(array $data)
    {
        return $this->shiftRepo->create($data);
    }

    public function updateShift(int $id, array $data)
    {
        $isBeingDeactivated = array_key_exists('is_active', $data) && !$data['is_active'];
        if ($isBeingDeactivated && $this->shiftRepo->find($id)->is_active) {
            $this->assertNoDriversOnTrip($id);
        }

        $shift = $this->shiftRepo->update($id, $data);
        $this->revokeDriversIfInactive($shift);
        return $shift;
    }

    public function deleteShift(int $id)
    {
        $shift = $this->shiftRepo->find($id);
        if ($shift->assignments()->exists()) {
            throw new DomainException('No se puede eliminar el horario porque tiene asignaciones.', DomainException::UNPROCESSABLE);
        }
        return $this->shiftRepo->delete($id);
    }

    public function toggleStatus(int $id)
    {
        if ($this->shiftRepo->find($id)->is_active) {
            $this->assertNoDriversOnTrip($id);
        }

        $shift = $this->shiftRepo->toggleStatus($id);
        $this->revokeDriversIfInactive($shift);
        return $shift;
    }

    private function assertNoDriversOnTrip(int $shiftId): void
    {
        $this->sessionRevocation->assertNoDriversOnTrip($this->assignmentRepo->getActiveUserIdsByShiftId($shiftId), 'el horario');
    }

    private function revokeDriversIfInactive(Shift $shift): void
    {
        if (!$shift->is_active) {
            $this->sessionRevocation->revokeDriversNoLongerAllowed($this->assignmentRepo->getActiveUserIdsByShiftId($shift->id), false);
        }
    }
}
