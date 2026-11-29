<?php

namespace Tests\Feature;

use App\Events\NewTripRequest;
use App\Events\TripExpired;
use App\Events\TripRequestRetried;
use App\Jobs\SendPushNotificationJob;
use App\Models\Event as CampusEvent;
use App\Models\State;
use App\Models\Trip;
use App\Models\User;
use App\Services\LocationService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\DatabaseTestCase;

class TripRequestDeliveryAndExpiryTest extends DatabaseTestCase
{
    private const EXPIRED_AGE_MINUTES = 2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.campus.geofence_enabled' => false]);
    }

    private function setOnline(User $driver): User
    {
        Cache::put(LocationService::getDriverOnlineKey($driver->id), true, 60);

        return $driver;
    }

    private function putInActiveEvent(User $driver): void
    {
        $event = CampusEvent::create([
            'name' => 'Feria',
            'start_date' => now()->subHour(),
            'end_date' => now()->addHour(),
            'is_active' => true,
        ]);
        $event->assignments()->sync([$driver->assignment->id]);
    }

    private function requestTripAs(User $passenger)
    {
        return $this->actingAs($passenger, 'api')->postJson('/api/trips/request', [
            'origin_lat' => -0.96,
            'origin_lng' => -80.74,
            'origin_address' => 'Entrada',
            'destination_lat' => -0.94,
            'destination_lng' => -80.73,
            'destination_address' => 'Biblioteca',
            'distance' => 1.2,
            'passengers_count' => 1,
        ]);
    }

    public function test_new_trip_request_only_reaches_eligible_drivers(): void
    {
        Event::fake([NewTripRequest::class]);
        $eligibleDriver = $this->setOnline($this->createOperatingDriver());
        $eventDriver = $this->setOnline($this->createOperatingDriver());
        $busyDriver = $this->setOnline($this->createOperatingDriver());
        $this->createOperatingDriver(); // never pings: offline
        $this->putInActiveEvent($eventDriver);
        $this->createTripWithPassenger($this->createUserWithRole('pasajero'), State::ACCEPTED, ['driver_id' => $busyDriver->id]);

        $this->requestTripAs($this->createUserWithRole('pasajero'))->assertStatus(201);

        Event::assertDispatchedTimes(NewTripRequest::class, 1);
        Event::assertDispatched(NewTripRequest::class, fn (NewTripRequest $event) => $event->driverId === $eligibleDriver->id);
    }

    public function test_request_without_eligible_drivers_is_still_created(): void
    {
        Event::fake([NewTripRequest::class]);

        $this->requestTripAs($this->createUserWithRole('pasajero'))->assertStatus(201);

        Event::assertNotDispatched(NewTripRequest::class);
        $this->assertSame(1, Trip::where('state_id', State::REQUESTED)->count());
    }

    public function test_driver_in_an_active_event_cannot_accept_a_trip(): void
    {
        Bus::fake([SendPushNotificationJob::class]);
        $driver = $this->createOperatingDriver();
        $this->putInActiveEvent($driver);
        $trip = $this->createTripWithPassenger($this->createUserWithRole('pasajero'));

        $this->actingAs($driver, 'api')->postJson("/api/trips/{$trip->id}/accept")->assertStatus(409);

        $this->assertSame(State::REQUESTED, $trip->fresh()->state_id);
    }

    public function test_request_below_the_attempt_limit_is_retried_without_expiring(): void
    {
        Event::fake([TripExpired::class, TripRequestRetried::class]);
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subMinutes(self::EXPIRED_AGE_MINUTES),
            'request_attempt' => State::MAX_REQUEST_ATTEMPTS - 2,
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::CANCELLED, $trip->fresh()->state_id);
        $newTrip = Trip::where('state_id', State::REQUESTED)->firstOrFail();
        $this->assertSame(State::MAX_REQUEST_ATTEMPTS - 1, $newTrip->request_attempt);
        Event::assertNotDispatched(TripExpired::class);
        // The passenger counts attempts from 1, and must learn the id of the trip that replaced theirs.
        Event::assertDispatched(TripRequestRetried::class, fn (TripRequestRetried $event) => $event->passengerId === $passenger->id
            && $event->tripId === $newTrip->id
            && $event->attemptNumber === State::MAX_REQUEST_ATTEMPTS);
    }

    public function test_request_at_the_attempt_limit_expires_and_notifies_the_passenger(): void
    {
        Event::fake([TripExpired::class]);
        Bus::fake([SendPushNotificationJob::class]);
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subMinutes(self::EXPIRED_AGE_MINUTES),
            'request_attempt' => State::MAX_REQUEST_ATTEMPTS - 1,
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::EXPIRED, $trip->fresh()->state_id);
        $this->assertSame(1, Trip::count());
        $this->assertNull($this->actingAs($passenger, 'api')->getJson('/api/trips/current')->json('id'));
        Event::assertDispatched(TripExpired::class, fn (TripExpired $event) => $event->tripId === $trip->id && $event->passengerId === $passenger->id);
        Bus::assertDispatched(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $passenger->id
            && $job->title === 'Solicitud expirada');
    }

    public function test_a_request_left_unattended_longer_than_the_whole_retry_chain_is_expired_not_revived(): void
    {
        Event::fake([TripExpired::class]);
        $passenger = $this->createUserWithRole('pasajero');
        $trip = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subDays(30),
            'request_attempt' => 0,
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::EXPIRED, $trip->fresh()->state_id);
        $this->assertSame(0, Trip::where('state_id', State::REQUESTED)->count());
        Event::assertDispatched(TripExpired::class);
    }

    public function test_a_request_is_expired_once_when_the_passenger_already_has_another_active_trip(): void
    {
        Event::fake([TripExpired::class]);
        $passenger = $this->createUserWithRole('pasajero');
        $driver = $this->createOperatingDriver();
        $otherTrip = $this->createTripWithPassenger($passenger, State::STARTED, ['driver_id' => $driver->id]);
        $otherTrip->tripPassengers()->update(['status' => 'boarded']);
        $staleRequest = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subMinutes(self::EXPIRED_AGE_MINUTES),
            'request_attempt' => 0,
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::EXPIRED, $staleRequest->fresh()->state_id);
        $this->assertSame(State::STARTED, $otherTrip->fresh()->state_id);
        $this->assertSame(0, Trip::where('state_id', State::REQUESTED)->count());
    }
}
