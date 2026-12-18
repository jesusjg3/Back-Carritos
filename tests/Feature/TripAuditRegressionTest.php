<?php

namespace Tests\Feature;

use App\Events\PassengerCancelledTrip;
use App\Events\TripAccepted;
use App\Events\TripStarted;
use App\Jobs\SendPushNotificationJob;
use App\Models\Permission;
use App\Models\State;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\Vehicle;
use App\Repositories\TripRepository;
use App\Services\LocationService;
use Database\Seeders\DestinationSeeder;
use Database\Seeders\DummyDataSeeder;
use Database\Seeders\VehicleSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\DatabaseTestCase;

/**
 * Why: regressions found by the code audit of the thesis alignment work.
 */
class TripAuditRegressionTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SendPushNotificationJob::class]);
    }

    public function test_recovered_trip_carries_the_driver_location_time(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);
        $locationTime = now()->subMinutes(3)->toIso8601String();
        Cache::put(LocationService::getDriverLocationKey($driver->id), [
            'driver_id' => $driver->id,
            'latitude' => -0.9525,
            'longitude' => -80.7450,
            'updated_at' => $locationTime,
        ]);

        $this->actingAs($passenger, 'api')
            ->getJson('/api/trips/current')
            ->assertStatus(200)
            ->assertJsonPath('trip.driver.last_update', $locationTime);
    }

    public function test_accepted_and_started_events_carry_the_driver_location_time(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $trip = $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);
        $locationTime = now()->subMinutes(2)->toIso8601String();
        Cache::put(LocationService::getDriverLocationKey($driver->id), [
            'latitude' => -0.9525,
            'longitude' => -80.7450,
            'updated_at' => $locationTime,
        ]);

        $this->assertSame($locationTime, (new TripAccepted($trip))->broadcastWith()['trip']['driver']['last_update']);
        $this->assertSame($locationTime, (new TripStarted($trip))->broadcastWith()['trip']['driver']['last_update']);
    }

    public function test_admin_trip_history_shows_the_vehicle_and_lifecycle_times(): void
    {
        $admin = $this->createUserWithRole('admin');
        $admin->permissions()->attach(Permission::where('name', 'view_history')->value('id'));
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $vehicle = Vehicle::firstOrFail();
        $acceptedAt = now()->subMinutes(10);
        $this->createTripWithPassenger($passenger, State::FINISHED, [
            'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id,
            'accepted_at' => $acceptedAt,
            'started_at' => $acceptedAt->copy()->addMinutes(2),
            'finished_at' => $acceptedAt->copy()->addMinutes(8),
        ]);

        $historyTrip = $this->actingAs($admin, 'api')->getJson('/api/trips')->assertStatus(200)->json('data.0');

        // A soft-deleted vehicle must still appear on the trips it did.
        $vehicle->delete();
        $historyTrip = $this->actingAs($admin, 'api')->getJson('/api/trips')->assertStatus(200)->json('data.0');

        $this->assertSame($vehicle->plate, $historyTrip['vehicle']['plate']);
        $this->assertNotNull($historyTrip['accepted_at']);
        $this->assertNotNull($historyTrip['started_at']);
        $this->assertNotNull($historyTrip['finished_at']);
    }

    public function test_passenger_cancelling_their_own_trip_is_not_told_that_the_driver_cancelled(): void
    {
        Event::fake([PassengerCancelledTrip::class]);
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $trip = $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['status' => TripPassenger::STATUS_ACCEPTED]);

        $this->actingAs($passenger, 'api')->deleteJson("/api/trips/{$trip->id}/cancel")->assertStatus(200);

        Event::assertDispatched(PassengerCancelledTrip::class, function (PassengerCancelledTrip $cancelEvent) use ($driver, $passenger) {
            $channelNames = collect($cancelEvent->broadcastOn())->map(fn ($channel) => $channel->name)->all();

            return in_array('private-driver.' . $driver->id, $channelNames, true)
                && !in_array('private-passenger.' . $passenger->id, $channelNames, true);
        });
    }

    public function test_wait_time_report_includes_the_time_until_physical_pickup(): void
    {
        $admin = $this->createUserWithRole('admin');
        $admin->permissions()->attach(Permission::where('name', 'view_passenger_reports')->value('id'));
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $acceptedAt = now()->subMinutes(30);
        $trip = $this->createTripWithPassenger($passenger, State::FINISHED, [
            'driver_id' => $driver->id,
            'accepted_at' => $acceptedAt,
            'started_at' => $acceptedAt->copy()->addMinutes(6),
            'finished_at' => $acceptedAt->copy()->addMinutes(15),
        ]);
        $trip->tripPassengers()->update(['status' => TripPassenger::STATUS_DROPPED_OFF, 'boarded_at' => $acceptedAt->copy()->addMinutes(6)]);

        $waitTimes = $this->actingAs($admin, 'api')->getJson('/api/reports/all-summary')->assertStatus(200)->json('wait_times');

        $this->assertEqualsWithDelta(6.0, (float) $waitTimes[0]['avg_pickup_minutes'], 0.1);
    }

    public function test_dropped_off_passenger_is_not_matched_again_to_the_same_running_trip(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $trip = $this->createTripWithPassenger($passenger, State::STARTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['status' => TripPassenger::STATUS_DROPPED_OFF]);

        $candidateTripIds = app(TripRepository::class)->findActiveTripsForRoute(1, $passenger->id)->pluck('id');

        $this->assertNotContains($trip->id, $candidateTripIds);
    }

    public function test_seeded_finished_trips_have_timestamps_vehicle_and_boarding_time(): void
    {
        $this->seed([DestinationSeeder::class, VehicleSeeder::class, DummyDataSeeder::class]);

        $finishedTrips = Trip::where('state_id', State::FINISHED)->get();
        $this->assertNotEmpty($finishedTrips);
        foreach ($finishedTrips as $finishedTrip) {
            $this->assertNotNull($finishedTrip->accepted_at);
            $this->assertNotNull($finishedTrip->vehicle_id);
            $this->assertTrue($finishedTrip->finished_at->greaterThan($finishedTrip->started_at));
        }
        $this->assertSame(0, DB::table('trip_passengers')
            ->whereIn('trip_id', $finishedTrips->pluck('id'))
            ->whereNull('boarded_at')
            ->count());
    }
}
