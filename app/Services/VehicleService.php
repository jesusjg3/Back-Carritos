<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Repositories\AssignmentRepository;
use App\Repositories\VehicleRepository;

class VehicleService
{
    private const STATUS_INACTIVE = 'inactive';

    protected VehicleRepository $vehicleRepo;
    protected AssignmentRepository $assignmentRepo;
    protected SessionRevocationService $sessionRevocation;

    public function __construct(
        VehicleRepository $vehicleRepo,
        AssignmentRepository $assignmentRepo,
        SessionRevocationService $sessionRevocation
    ) {
        $this->vehicleRepo = $vehicleRepo;
        $this->assignmentRepo = $assignmentRepo;
        $this->sessionRevocation = $sessionRevocation;
    }

    public function getAllVehicles($search = null, $status = null, $perPage = 10)
    {
        return $this->vehicleRepo->all($search, $status, $perPage);
    }

    public function getVehicleById(int $id)
    {
        return $this->vehicleRepo->find($id);
    }

    public function createVehicle(array $data)
    {
        return $this->vehicleRepo->create($data);
    }

    public function updateVehicle(int $id, array $data)
    {
        $isBeingDeactivated = ($data['status'] ?? null) === self::STATUS_INACTIVE
            && $this->vehicleRepo->find($id)->status !== self::STATUS_INACTIVE;
        if ($isBeingDeactivated) {
            $this->sessionRevocation->assertNoDriversOnTrip($this->assignmentRepo->getActiveUserIdsByVehicleId($id), 'el vehículo');
        }

        $vehicle = $this->vehicleRepo->update($id, $data);

        if ($vehicle->status === self::STATUS_INACTIVE) {
            $this->sessionRevocation->revokeDriversNoLongerAllowed($this->assignmentRepo->getActiveUserIdsByVehicleId($id), false);
        }

        return $vehicle;
    }

    public function deleteVehicle(int $id)
    {
        $vehicle = $this->vehicleRepo->find($id);
        if ($vehicle->assignments()->exists()) {
            throw new DomainException('No se puede eliminar el vehículo porque tiene asignaciones.', DomainException::CONFLICT);
        }
        return $this->vehicleRepo->delete($id);
    }
}
