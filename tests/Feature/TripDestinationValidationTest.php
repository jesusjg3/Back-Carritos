<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Helpers\GeoHelper;
use App\Models\Destination;
use App\Models\Trip;
use Illuminate\Support\Facades\Bus;
use Tests\DatabaseTestCase;

/**
 * Why: the thesis states the server checks the service area for the trip, and a destination
 * disabled by the admin must not be bookable from a passenger's stale destination list.
 */
class TripDestinationValidationTest extends DatabaseTestCase
{
    private const UNAVAILABLE_DESTINATION_MESSAGE = 'Ese destino ya no está disponible, elige otro.';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SendPushNotificationJob::class]);
        config([
            'services.campus.geofence_enabled' => true,
            'services.campus.latitude' => -0.9525,
            'services.campus.longitude' => -80.7450,
            'services.campus.radius_km' => 1.5,
        ]);
    }

    private function tripPayload(array $overrides = []): array
    {
        return array_merge([
            'origin_lat' => -0.9530,
            'origin_lng' => -80.7440,
            'origin_address' => 'Campus Entrance',
            'destination_lat' => -0.9450,
            'destination_lng' => -80.7400,
            'destination_address' => 'Library',
            'distance' => 1.2,
            'passengers_count' => 1,
        ], $overrides);
    }

    private function createDestination(bool $isActive): Destination
    {
        return Destination::create([
            'name' => 'Facultad',
            'latitude' => -0.9450,
            'longitude' => -80.7400,
            'address' => 'Library',
            'is_active' => $isActive,
        ]);
    }

    public function test_destination_outside_the_service_area_is_rejected(): void
    {
        $passenger = $this->createUserWithRole('pasajero');

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['destination_lat' => -1.5, 'destination_lng' => -80.0]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['destination_lat']);

        $this->assertDatabaseCount('trips', 0);
    }

    public function test_destination_outside_the_service_area_is_accepted_when_geofence_is_disabled(): void
    {
        config(['services.campus.geofence_enabled' => false]);
        $passenger = $this->createUserWithRole('pasajero');

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['destination_lat' => -1.5, 'destination_lng' => -80.0]))
            ->assertStatus(201);
    }

    public function test_inactive_saved_destination_is_rejected(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $destination = $this->createDestination(false);

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['destination_id' => $destination->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['destination_id' => self::UNAVAILABLE_DESTINATION_MESSAGE]);

        $this->assertDatabaseCount('trips', 0);
    }

    public function test_deleted_saved_destination_is_rejected(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $destination = $this->createDestination(true);
        $destination->delete();

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['destination_id' => $destination->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['destination_id' => self::UNAVAILABLE_DESTINATION_MESSAGE]);
    }

    public function test_active_saved_destination_is_accepted(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $destination = $this->createDestination(true);

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['destination_id' => $destination->id]))
            ->assertStatus(201);
    }

    public function test_custom_destination_without_id_is_accepted(): void
    {
        $passenger = $this->createUserWithRole('pasajero');

        $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload())
            ->assertStatus(201);
    }

    public function test_trip_distance_is_computed_by_the_server_instead_of_the_client_value(): void
    {
        $passenger = $this->createUserWithRole('pasajero');

        $tripId = $this->actingAs($passenger, 'api')
            ->postJson('/api/trips/request', $this->tripPayload(['distance' => 999]))
            ->assertStatus(201)
            ->json('id');

        $expectedKilometers = round(GeoHelper::calculateDistanceKm(-0.9530, -80.7440, -0.9450, -80.7400), 2);
        $this->assertEqualsWithDelta($expectedKilometers, (float) Trip::findOrFail($tripId)->distance, 0.01);
    }
}
