<?php

namespace App\Services;

use App\Repositories\DestinationRepository;
use App\Support\PaginationLimit;

class DestinationService
{
    protected DestinationRepository $destinationRepo;

    public function __construct(DestinationRepository $destinationRepo)
    {
        $this->destinationRepo = $destinationRepo;
    }

    public function getAllDestinations()
    {
        return $this->destinationRepo->all();
    }

    public function getAllAdminDestinations()
    {
        return $this->destinationRepo->allIncludeInactive();
    }

    public function listDestinations(array $filters, $user = null)
    {
        $wantsOnlyActive = isset($filters['only_active']) && filter_var($filters['only_active'], FILTER_VALIDATE_BOOLEAN);

        // The public list must never expose inactive or soft-deleted destinations.
        if ($wantsOnlyActive || !$this->canManageDestinations($user)) {
            return $this->destinationRepo->all();
        }

        if (isset($filters['per_page'])) {
            return $this->destinationRepo->paginateAdminDestinations(
                PaginationLimit::clamp((int) $filters['per_page']),
                $filters['search'] ?? null,
                $filters['status'] ?? null
            );
        }

        return $this->destinationRepo->allIncludeInactive();
    }

    public function getDestinationById(int $id, $user = null)
    {
        return $this->canManageDestinations($user)
            ? $this->destinationRepo->find($id)
            : $this->destinationRepo->findActive($id);
    }

    private function canManageDestinations($user): bool
    {
        return $user && $user->hasPermission('manage_destinations');
    }

    public function createDestination(array $data)
    {
        return $this->destinationRepo->create($data);
    }

    public function updateDestination(int $id, array $data)
    {
        return $this->destinationRepo->update($id, $data);
    }

    public function deleteDestination(int $id)
    {
        return $this->destinationRepo->delete($id);
    }

    public function toggleDestinationStatus(int $id)
    {
        return $this->destinationRepo->toggleStatus($id);
    }
}
