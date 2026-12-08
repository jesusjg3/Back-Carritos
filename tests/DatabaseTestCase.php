<?php

namespace Tests;

use App\Models\Assignment;
use App\Models\Rol;
use App\Models\Shift;
use App\Models\Vehicle;
use App\Models\State;
use App\Models\Trip;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolSeeder;
use Database\Seeders\StateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

abstract class DatabaseTestCase extends TestCase
{
    use RefreshDatabase;

    private const TEST_DATABASE_MARKER = 'test';

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase drops every table: refuse to run against a database that is not obviously a test one.
        $databaseName = DB::connection()->getDatabaseName();
        if (!str_contains($databaseName, self::TEST_DATABASE_MARKER)) {
            $this->fail("Refusing to run destructive tests against database '{$databaseName}'.");
        }

        $this->seed([RolSeeder::class, StateSeeder::class, PermissionSeeder::class]);
    }

    protected function createUserWithRole(string $roleName, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'rol_id' => Rol::where('rol_name', $roleName)->firstOrFail()->id,
        ], $attributes));
    }

    /** A driver that passes the access rule: active assignment with an active shift and an available vehicle. */
    protected function createOperatingDriver(array $userAttributes = [], array $shiftAttributes = [], array $vehicleAttributes = []): User
    {
        $driver = $this->createUserWithRole('conductor', $userAttributes);
        $shift = Shift::create(array_merge(
            ['name' => 'Todo el dia', 'start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
            $shiftAttributes
        ));
        $vehicle = Vehicle::create(array_merge(
            ['brand' => 'Marca', 'model' => 'Modelo', 'plate' => 'ABC-' . $driver->id, 'color' => 'Rojo', 'capacity' => 4, 'status' => 'active'],
            $vehicleAttributes
        ));
        Assignment::create(['user_id' => $driver->id, 'shift_id' => $shift->id, 'vehicle_id' => $vehicle->id, 'is_active' => true]);

        return $driver;
    }

    protected function createTripWithPassenger(User $passenger, int $stateId = State::REQUESTED, array $attributes = []): Trip
    {
        $trip = Trip::factory()->create(array_merge(['state_id' => $stateId], $attributes));
        $trip->tripPassengers()->create([
            'passenger_id' => $passenger->id,
            'status' => 'requested',
            'passengers_count' => 1,
        ]);

        return $trip;
    }
}
