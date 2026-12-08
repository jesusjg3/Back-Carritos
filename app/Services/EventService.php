<?php

namespace App\Services;

use App\Repositories\AssignmentRepository;
use App\Repositories\EventRepository;
use Illuminate\Support\Facades\DB;

class EventService
{
    protected EventRepository $eventRepo;
    protected AssignmentRepository $assignmentRepo;
    protected SessionRevocationService $sessionRevocation;

    public function __construct(
        EventRepository $eventRepo,
        AssignmentRepository $assignmentRepo,
        SessionRevocationService $sessionRevocation
    ) {
        $this->eventRepo = $eventRepo;
        $this->assignmentRepo = $assignmentRepo;
        $this->sessionRevocation = $sessionRevocation;
    }

    public function getAllEvents($search = null, $itemsPerPage = 15, $status = null)
    {
        return $this->eventRepo->all($search, $itemsPerPage, $status);
    }

    public function getEventById(int $id)
    {
        return $this->eventRepo->find($id);
    }

    public function createEvent(array $data)
    {
        $createdEvent = DB::transaction(function () use ($data) {
            $eventData = collect($data)->only(['name', 'description', 'start_date', 'end_date', 'is_active'])->toArray();
            $event = $this->eventRepo->create($eventData);

            if (isset($data['assignment_ids'])) {
                $this->eventRepo->syncAssignments($event, $data['assignment_ids']);
            }

            return $this->eventRepo->find($event->id);
        });

        LocationService::forgetActiveEventVehicleIds();
        return $createdEvent;
    }

    public function updateEvent(int $id, array $data)
    {
        $assignmentIdsBefore = $this->eventRepo->find($id)->assignments->pluck('id')->all();

        $updatedEvent = DB::transaction(function () use ($id, $data) {
            $eventData = collect($data)->only(['name', 'description', 'start_date', 'end_date', 'is_active'])->toArray();
            $event = $this->eventRepo->update($id, $eventData);

            if (isset($data['assignment_ids'])) {
                $this->eventRepo->syncAssignments($event, $data['assignment_ids']);
            }

            return $this->eventRepo->find($event->id);
        });

        $assignmentIdsAfter = $updatedEvent->assignments->pluck('id')->all();
        $this->applyEventChange(array_merge($assignmentIdsBefore, $assignmentIdsAfter));
        return $updatedEvent;
    }

    public function deleteEvent(int $id)
    {
        $assignmentIds = $this->eventRepo->find($id)->assignments->pluck('id')->all();

        $deleted = $this->eventRepo->delete($id);
        $this->applyEventChange($assignmentIds);
        return $deleted;
    }

    /**
     * Drivers that were operating only thanks to the event lose access with it, so the shift window
     * is enforced when re-evaluating them.
     */
    private function applyEventChange(array $assignmentIds): void
    {
        LocationService::forgetActiveEventVehicleIds();
        $this->sessionRevocation->revokeDriversNoLongerAllowed(
            $this->assignmentRepo->getUserIdsByAssignmentIds($assignmentIds),
            true
        );
    }
}
