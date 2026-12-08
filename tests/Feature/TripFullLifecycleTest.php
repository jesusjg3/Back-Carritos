<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\Assignment;
use App\Models\State;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/**
 * Why: the thesis measures time to acceptance and to pickup from the stored timestamps, keeps the
 * vehicle related to each trip, and relies on a row lock so two drivers cannot take the same trip.
 */
class TripFullLifecycleTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SendPushNotificationJob::class]);
        config(['services.campus.geofence_enabled' => false]);
    }

    private function requestTripAs(User $passenger): int
    {
        return $this->actingAs($passenger, 'api')->postJson('/api/trips/request', [
            'origin_lat' => -0.9530,
            'origin_lng' => -80.7440,
            'origin_address' => 'Campus Entrance',
            'destination_lat' => -0.9450,
            'destination_lng' => -80.7400,
            'destination_address' => 'Library',
            'distance' => 1.2,
            'passengers_count' => 1,
        ])->assertStatus(201)->json('id');
    }

    public function test_accepting_a_trip_stores_the_driver_vehicle_and_acceptance_time(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $tripId = $this->requestTripAs($passenger);

        $this->actingAs($driver, 'api')->postJson("/api/trips/{$tripId}/accept")->assertStatus(200);

        $trip = Trip::findOrFail($tripId);
        $activeVehicleId = Assignment::where('user_id', $driver->id)->where('is_active', true)->value('vehicle_id');
        $this->assertSame($activeVehicleId, $trip->vehicle_id);
        $this->assertNotNull($trip->accepted_at);
    }

    public function test_full_trip_flow_finishes_with_boarding_and_finish_times(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $tripId = $this->requestTripAs($passenger);

        $this->actingAs($driver, 'api');
        $this->postJson("/api/trips/{$tripId}/accept")->assertStatus(200);
        // Starting the trip auto-boards every accepted passenger.
        $this->postJson("/api/trips/{$tripId}/start")->assertStatus(200);
        $this->assertNotNull($this->boardedAt($tripId, $passenger->id));
        $this->postJson("/api/trips/{$tripId}/dropoff/{$passenger->id}")->assertSuccessful();
        $this->postJson("/api/trips/{$tripId}/finish")->assertSuccessful();

        $trip = Trip::findOrFail($tripId);
        $this->assertSame(State::FINISHED, $trip->state_id);
        $this->assertNotNull($trip->started_at);
        $this->assertNotNull($trip->finished_at);
    }

    public function test_boarding_a_passenger_who_joined_a_started_trip_stores_the_boarding_time(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $trip = $this->createTripWithPassenger($passenger, State::STARTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['status' => 'accepted']);

        $this->actingAs($driver, 'api')->postJson("/api/trips/{$trip->id}/board/{$passenger->id}")->assertStatus(200);

        $this->assertNotNull($this->boardedAt($trip->id, $passenger->id));
    }

    public function test_second_driver_cannot_accept_an_already_accepted_trip(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $firstDriver = $this->createOperatingDriver();
        $secondDriver = $this->createOperatingDriver();
        $tripId = $this->requestTripAs($passenger);

        $this->actingAs($firstDriver, 'api')->postJson("/api/trips/{$tripId}/accept")->assertStatus(200);
        $secondAttempt = $this->actingAs($secondDriver, 'api')->postJson("/api/trips/{$tripId}/accept");

        $this->assertTrue($secondAttempt->isClientError(), 'Second accept must be rejected with a 4xx.');
        $this->assertSame($firstDriver->id, Trip::findOrFail($tripId)->driver_id);
    }

    private function boardedAt(int $tripId, int $passengerId): ?string
    {
        return DB::table('trip_passengers')->where('trip_id', $tripId)->where('passenger_id', $passengerId)->value('boarded_at');
    }
}
