<?php

namespace Tests\Feature;

use App\Exceptions\DomainException;
use App\Models\Assignment;
use App\Models\Shift;
use App\Models\State;
use App\Services\ShiftService;
use App\Services\VehicleService;
use Tests\DatabaseTestCase;

class ShiftVehicleDeactivationGuardTest extends DatabaseTestCase
{
    private function startTripFor(\App\Models\User $driver): \App\Models\Trip
    {
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::STARTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['status' => 'boarded']);

        return $trip;
    }

    public function test_shift_with_a_driver_on_a_trip_cannot_be_deactivated_until_the_trip_ends(): void
    {
        $driver = $this->createOperatingDriver();
        $trip = $this->startTripFor($driver);
        $shiftId = Assignment::where('user_id', $driver->id)->value('shift_id');

        try {
            app(ShiftService::class)->toggleStatus($shiftId);
            $this->fail('The shift was deactivated while a driver was on a trip.');
        } catch (DomainException $domainException) {
            $this->assertSame(DomainException::CONFLICT, $domainException->getCode());
            $this->assertStringContainsString('1 conductor(es) con viaje en curso', $domainException->getMessage());
        }
        $this->assertTrue(Shift::find($shiftId)->is_active);

        $trip->update(['state_id' => State::FINISHED]);
        app(ShiftService::class)->toggleStatus($shiftId);
        $this->assertFalse(Shift::find($shiftId)->is_active);
    }

    public function test_updating_a_shift_to_inactive_is_blocked_the_same_way(): void
    {
        $driver = $this->createOperatingDriver();
        $this->startTripFor($driver);
        $shiftId = Assignment::where('user_id', $driver->id)->value('shift_id');

        $this->expectException(DomainException::class);
        app(ShiftService::class)->updateShift($shiftId, ['is_active' => false]);
    }

    public function test_vehicle_with_a_driver_on_a_trip_cannot_be_set_to_inactive_but_maintenance_is_allowed(): void
    {
        $driver = $this->createOperatingDriver();
        $this->startTripFor($driver);
        $vehicleId = Assignment::where('user_id', $driver->id)->value('vehicle_id');

        app(VehicleService::class)->updateVehicle($vehicleId, ['status' => 'maintenance']);
        $this->assertSame('maintenance', \App\Models\Vehicle::find($vehicleId)->status);

        $this->expectException(DomainException::class);
        app(VehicleService::class)->updateVehicle($vehicleId, ['status' => 'inactive']);
    }

    public function test_a_driver_with_a_deactivated_shift_can_still_go_offline_but_not_send_locations(): void
    {
        $driver = $this->createOperatingDriver();
        $shiftId = Assignment::where('user_id', $driver->id)->value('shift_id');
        app(ShiftService::class)->toggleStatus($shiftId);

        $this->actingAs($driver, 'api')->postJson('/api/driver/offline')->assertOk();
        $this->actingAs($driver, 'api')->postJson('/api/driver/location', ['latitude' => -0.95, 'longitude' => -80.74])
            ->assertStatus(403)->assertJsonPath('code', 'ASSIGNMENT_INACTIVE');
    }

    public function test_shift_without_drivers_on_trips_still_deactivates(): void
    {
        $driver = $this->createOperatingDriver();
        $shiftId = Assignment::where('user_id', $driver->id)->value('shift_id');

        app(ShiftService::class)->toggleStatus($shiftId);

        $this->assertFalse(Shift::find($shiftId)->is_active);
    }
}
