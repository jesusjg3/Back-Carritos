<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Trip;
use App\Models\State;
use Illuminate\Support\Facades\Hash;

/**
 * Comprehensive feature tests for the trip lifecycle.
 *
 * Why: Guarantees that the core business flows (request, start, cancel)
 * respect geofence configuration and role based permissions. This prevents
 * regressions when new features modify the request validation or state
 * transitions.
 */
class TripLifecycleTest extends TestCase
{
    /**
     * Helper to create a user and assign a role.
     */
    private function createUserWithRole(string $roleName): User
    {
        $user = User::factory()->create([
            'email'    => "{$roleName}@example.com",
            'password' => Hash::make('password'),
        ]);
        $user->assignRole($roleName);
        return $user;
    }

    /**
     * Passenger can request a trip when the origin lies inside the campus geofence.
     */
    public function test_passenger_can_request_trip_inside_geofence(): void
    {
        // Enable geofence for the test.
        config([
            'services.campus.geofence_enabled' => true,
            'services.campus.latitude'          => -0.9525,
            'services.campus.longitude'         => -80.7450,
            'services.campus.radius_km'         => 1.5,
        ]);

        $passenger = $this->createUserWithRole('pasajero');

        $payload = [
            'origin_lat'          => -0.96,
            'origin_lng'          => -80.74,
            'origin_address'      => 'Campus Entrance',
            'destination_lat'     => -0.94,
            'destination_lng'     => -80.73,
            'destination_address' => 'Library',
            'distance'            => 1.2,
            'passengers_count'    => 1,
        ];

        $response = $this->actingAs($passenger, 'api')
                         ->postJson('/api/trips/request', $payload);

        $response->assertStatus(201)
                 ->assertJsonStructure(['id', 'state', 'origin', 'destination']);
    }

    /**
     * Passenger cannot request a trip when the origin is outside the geofence
     * and the geofence is enabled.
     */
    public function test_passenger_cannot_request_trip_outside_geofence_when_enabled(): void
    {
        config([
            'services.campus.geofence_enabled' => true,
            'services.campus.latitude'          => -0.9525,
            'services.campus.longitude'         => -80.7450,
            'services.campus.radius_km'         => 1.5,
        ]);

        $passenger = $this->createUserWithRole('pasajero');

        $payload = [
            'origin_lat'          => -1.5, // far outside the radius
            'origin_lng'          => -80.0,
            'origin_address'      => 'Outside Campus',
            'destination_lat'     => -0.94,
            'destination_lng'     => -80.73,
            'destination_address' => 'Library',
            'distance'            => 5.0,
            'passengers_count'    => 1,
        ];

        $response = $this->actingAs($passenger, 'api')
                         ->postJson('/api/trips/request', $payload);

        $response->assertStatus(422)
                 ->assertJsonValidationErrors(['origin_lat']);
    }

    /**
     * When the geofence is disabled the same payload as above should be accepted.
     */
    public function test_passenger_can_request_trip_outside_geofence_when_disabled(): void
    {
        config([
            'services.campus.geofence_enabled' => false,
        ]);

        $passenger = $this->createUserWithRole('pasajero');

        $payload = [
            'origin_lat'          => -1.5,
            'origin_lng'          => -80.0,
            'origin_address'      => 'Outside Campus',
            'destination_lat'     => -0.94,
            'destination_lng'     => -80.73,
            'destination_address' => 'Library',
            'distance'            => 5.0,
            'passengers_count'    => 1,
        ];

        $response = $this->actingAs($passenger, 'api')
                         ->postJson('/api/trips/request', $payload);

        $response->assertStatus(201);
    }

    /**
     * Driver (conductor) can start a trip that is in ACCEPTED state.
     */
    public function test_driver_can_start_accepted_trip(): void
    {
        $driver = $this->createUserWithRole('conductor');

        $trip = Trip::factory()->create([
            'state'     => State::ACCEPTED,
            'driver_id' => $driver->id,
        ]);

        $response = $this->actingAs($driver, 'api')
                         ->postJson("/api/trips/{$trip->id}/start", []);

        $response->assertStatus(200)
                 ->assertJsonFragment(['state' => State::STARTED]);
    }

    /**
     * Passenger cannot cancel a trip they did not start; only conductor or admin may.
     */
    public function test_passenger_cannot_cancel_trip_they_did_not_start(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver    = $this->createUserWithRole('conductor');

        $trip = Trip::factory()->create([
            'state'     => State::ACCEPTED,
            'driver_id' => $driver->id,
        ]);

        $response = $this->actingAs($passenger, 'api')
                         ->deleteJson("/api/trips/{$trip->id}/cancel");

        $response->assertStatus(403);
    }
}
?>
