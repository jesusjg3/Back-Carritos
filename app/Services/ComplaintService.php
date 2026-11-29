<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Repositories\ComplaintRepository;
use App\Repositories\TripRepository;

class ComplaintService
{
    public function __construct(
        protected ComplaintRepository $complaintRepo,
        protected TripRepository $tripRepo
    ) {
    }

    public function getAllComplaints($search = null, $perPage = 10, $status = null)
    {
        return $this->complaintRepo->all($search, $perPage, $status);
    }

    public function getComplaintById(int $id)
    {
        return $this->complaintRepo->find($id);
    }

    public function createComplaint(array $data, int $userId)
    {
        if (!empty($data['trip_id']) && !$this->tripRepo->userTookPartInTrip($data['trip_id'], $userId)) {
            throw new DomainException('Solo puedes reportar viajes en los que participaste.', DomainException::FORBIDDEN);
        }

        $data['user_id'] = $userId;
        $data['status'] = 'pending';
        return $this->complaintRepo->create($data);
    }

    public function updateComplaintStatus(int $id, array $data)
    {
        return $this->complaintRepo->update($id, $data);
    }
}
