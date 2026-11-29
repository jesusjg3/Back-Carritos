<?php

namespace Tests\Feature;

use App\Models\State;
use App\Models\TripPassenger;
use Tests\DatabaseTestCase;

class TripRatingDuplicateTest extends DatabaseTestCase
{
    public function test_rating_the_same_trip_twice_returns_conflict(): void
    {
        $driver = $this->createUserWithRole('conductor');
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::FINISHED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['status' => TripPassenger::STATUS_DROPPED_OFF]);

        $this->actingAs($passenger, 'api')->postJson("/api/trips/{$trip->id}/rate", ['score' => 5])->assertStatus(201);
        $secondResponse = $this->actingAs($passenger, 'api')->postJson("/api/trips/{$trip->id}/rate", ['score' => 1]);

        $secondResponse->assertStatus(409)->assertJson(['error' => 'Ya calificaste este viaje.']);
        $this->assertSame(1, $trip->ratings()->count());
    }
}
