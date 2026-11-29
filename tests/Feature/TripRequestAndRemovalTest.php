<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\State;
use App\Models\Trip;
use App\Models\TripPassenger;
use Illuminate\Support\Facades\Bus;
use Tests\DatabaseTestCase;

class TripRequestAndRemovalTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SendPushNotificationJob::class]);
        config(['services.campus.geofence_enabled' => false]);
    }

    private function tripPayload(): array
    {
        return [
            'origin_lat' => -0.96,
            'origin_lng' => -80.74,
            'origin_address' => 'Entrada',
            'destination_lat' => -0.94,
            'destination_lng' => -80.73,
            'destination_address' => 'Biblioteca',
            'distance' => 1.2,
            'passengers_count' => 1,
        ];
    }

    public function test_second_request_from_the_same_passenger_is_rejected_with_conflict(): void
    {
        $passenger = $this->createUserWithRole('pasajero');

        $this->actingAs($passenger, 'api')->postJson('/api/trips/request', $this->tripPayload())->assertStatus(201);
        $secondResponse = $this->actingAs($passenger, 'api')->postJson('/api/trips/request', $this->tripPayload());

        $secondResponse->assertStatus(409)->assertJson([
            'error' => 'Ya tienes un viaje activo.',
            'message' => 'Ya tienes un viaje activo.',
        ]);
        $this->assertSame(1, Trip::count());
    }

    public function test_rejecting_the_only_passenger_cancels_the_trip_without_telling_them(): void
    {
        $driver = $this->createOperatingDriver();
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);

        $this->actingAs($driver, 'api')
            ->postJson("/api/trips/{$trip->id}/reject-passenger/{$passenger->id}")
            ->assertOk();

        $this->assertSame(State::CANCELLED, $trip->fresh()->state_id);
        $this->assertSame(TripPassenger::STATUS_CANCELLED, $trip->tripPassengers()->value('status'));
        Bus::assertNotDispatched(SendPushNotificationJob::class, fn ($job) => $job->userId === $passenger->id);
    }

    public function test_rejecting_one_of_two_passengers_keeps_the_trip_open(): void
    {
        $driver = $this->createOperatingDriver();
        $rejectedPassenger = $this->createUserWithRole('pasajero');
        $keptPassenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($rejectedPassenger, State::ACCEPTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->create(['passenger_id' => $keptPassenger->id, 'status' => TripPassenger::STATUS_ACCEPTED]);

        $this->actingAs($driver, 'api')
            ->postJson("/api/trips/{$trip->id}/reject-passenger/{$rejectedPassenger->id}")
            ->assertOk();

        $this->assertSame(State::ACCEPTED, $trip->fresh()->state_id);
    }

    public function test_driver_cancelling_the_last_passenger_cancels_the_trip(): void
    {
        $driver = $this->createOperatingDriver();
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);

        $this->actingAs($driver, 'api')
            ->postJson("/api/trips/{$trip->id}/cancel-passenger/{$passenger->id}")
            ->assertOk();

        $this->assertSame(State::CANCELLED, $trip->fresh()->state_id);
    }

    public function test_passenger_cancelling_the_last_seat_cancels_the_trip(): void
    {
        $driver = $this->createOperatingDriver();
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);

        $this->actingAs($passenger, 'api')->deleteJson("/api/trips/{$trip->id}/cancel")->assertOk();

        $this->assertSame(State::CANCELLED, $trip->fresh()->state_id);
    }
}
