<?php

namespace App\Repositories;

use App\Models\TripRating;

class TripRatingRepository
{
    public function getAll()
    {
        return TripRating::all();
    }

    public function findById(int $id)
    {
        return TripRating::findOrFail($id);
    }

    public function existsFor(int $tripId, int $emitterId, int $receiverId): bool
    {
        return TripRating::where('trip_id', $tripId)
            ->where('emitter_id', $emitterId)
            ->where('receiver_id', $receiverId)
            ->exists();
    }

    public function create(array $data)
    {
        return TripRating::create($data);
    }

    public function update(int $id, array $data)
    {
        $tripRating = TripRating::findOrFail($id);
        $tripRating->update($data);

        return $tripRating;
    }

    public function delete(int $id)
    {
        $tripRating = TripRating::findOrFail($id);
        return $tripRating->delete();
    }
    public function getReceivedOneByUser(int $receiverId, int $perPage = 12)
    {
        return TripRating::where('receiver_id', $receiverId)
            ->with(['emitter'])
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }
}


