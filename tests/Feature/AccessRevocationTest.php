<?php

namespace Tests\Feature;

use App\Events\SessionRevoked;
use App\Exceptions\DomainException;
use App\Models\Event as CampusEvent;
use App\Models\State;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\DriverAccessService;
use App\Services\EventService;
use App\Services\LocationService;
use App\Services\ShiftService;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\DatabaseTestCase;

class AccessRevocationTest extends DatabaseTestCase
{
    // Any route behind driver_access works as a probe; /driver/offline is deliberately outside it.
    private const DRIVER_PROBE_ROUTE = '/api/driver/location';
    private const DRIVER_PROBE_PAYLOAD = ['latitude' => -0.9525, 'longitude' => -80.7450];
    private const ADMIN_ACTING_ID = 999;

    private function outsideShiftWindow(): array
    {
        return [
            'start_time' => now()->addHours(2)->format('H:i:s'),
            'end_time' => now()->addHours(3)->format('H:i:s'),
        ];
    }

    private function createActiveEventFor(User ...$drivers): CampusEvent
    {
        $event = CampusEvent::create([
            'name' => 'Feria',
            'start_date' => now()->subHour(),
            'end_date' => now()->addHour(),
            'is_active' => true,
        ]);
        $event->assignments()->sync(array_map(fn (User $driver) => $driver->assignment->id, $drivers));

        return $event;
    }

    public function test_login_and_per_request_check_share_the_same_rule(): void
    {
        $scenarios = [
            'inactive shift' => fn () => $this->createOperatingDriver([], ['is_active' => false]),
            'inactive vehicle' => fn () => $this->createOperatingDriver([], [], ['status' => 'inactive']),
            'no assignment' => fn () => $this->createUserWithRole('conductor'),
        ];

        foreach ($scenarios as $label => $createDriver) {
            $driver = $createDriver();

            $loginResponse = $this->postJson('/api/login', ['email' => $driver->email, 'password' => 'password']);
            $requestResponse = $this->actingAs($driver, 'api')->postJson(self::DRIVER_PROBE_ROUTE, self::DRIVER_PROBE_PAYLOAD);

            $loginResponse->assertStatus(401);
            $requestResponse->assertStatus(403)->assertJson([
                'code' => DriverAccessService::CODE_ASSIGNMENT_INACTIVE,
                'message' => $loginResponse->json('message'),
                'error' => $loginResponse->json('message'),
            ]);
            Cache::flush();
        }
    }

    public function test_shift_window_is_enforced_at_login_but_never_per_request(): void
    {
        $driver = $this->createOperatingDriver([], $this->outsideShiftWindow());

        $this->postJson('/api/login', ['email' => $driver->email, 'password' => 'password'])->assertStatus(401);
        $this->actingAs($driver, 'api')->postJson(self::DRIVER_PROBE_ROUTE, self::DRIVER_PROBE_PAYLOAD)->assertOk();
    }

    public function test_inactive_account_gets_403_with_account_code(): void
    {
        $driver = $this->createOperatingDriver(['is_active' => false]);

        $this->actingAs($driver, 'api')->postJson(self::DRIVER_PROBE_ROUTE, self::DRIVER_PROBE_PAYLOAD)
            ->assertStatus(403)
            ->assertJson(['code' => DriverAccessService::CODE_ACCOUNT_INACTIVE]);
    }

    public function test_deactivating_a_driver_or_passenger_with_a_trip_in_progress_is_blocked(): void
    {
        $driver = $this->createOperatingDriver();
        $passenger = $this->createUserWithRole('pasajero');
        $this->createTripWithPassenger($passenger, State::ACCEPTED, ['driver_id' => $driver->id]);

        foreach ([$driver, $passenger] as $blockedUser) {
            try {
                app(UserService::class)->toggleUserStatus($blockedUser->id, self::ADMIN_ACTING_ID);
                $this->fail('Deactivation should have been blocked.');
            } catch (DomainException $exception) {
                $this->assertSame(DomainException::CONFLICT, $exception->httpStatus());
                $this->assertSame('No se puede desactivar: tiene un viaje en curso.', $exception->getMessage());
            }
            $this->assertTrue($blockedUser->fresh()->is_active);
        }

        $this->expectException(DomainException::class);
        app(AssignmentService::class)->toggleStatus($driver->assignment->id);
    }

    public function test_deactivating_a_user_or_assignment_revokes_the_session(): void
    {
        Event::fake([SessionRevoked::class]);
        $driver = $this->createOperatingDriver();
        $otherDriver = $this->createOperatingDriver();
        $passenger = $this->createUserWithRole('pasajero');

        app(UserService::class)->toggleUserStatus($passenger->id, self::ADMIN_ACTING_ID);
        app(AssignmentService::class)->toggleStatus($driver->assignment->id);
        app(UserService::class)->toggleUserStatus($otherDriver->id, self::ADMIN_ACTING_ID);

        Event::assertDispatched(SessionRevoked::class, fn (SessionRevoked $event) => $event->userId === $passenger->id
            && $event->code === DriverAccessService::CODE_ACCOUNT_INACTIVE);
        Event::assertDispatched(SessionRevoked::class, fn (SessionRevoked $event) => $event->userId === $driver->id
            && $event->code === DriverAccessService::CODE_ASSIGNMENT_INACTIVE);
        Event::assertDispatched(SessionRevoked::class, fn (SessionRevoked $event) => $event->userId === $otherDriver->id);
    }

    public function test_deactivating_a_shift_is_blocked_while_any_driver_is_on_a_trip_then_revokes_everyone(): void
    {
        Event::fake([SessionRevoked::class]);
        $idleDriver = $this->createOperatingDriver();
        $busyDriver = $this->createOperatingDriver();
        $busyDriver->assignment->update(['shift_id' => $idleDriver->assignment->shift_id]);
        $trip = $this->createTripWithPassenger($this->createUserWithRole('pasajero'), State::STARTED, ['driver_id' => $busyDriver->id]);
        $shiftId = $idleDriver->assignment->shift_id;

        try {
            app(ShiftService::class)->toggleStatus($shiftId);
            $this->fail('The shift was deactivated while a driver was on a trip.');
        } catch (DomainException $domainException) {
            $this->assertSame(DomainException::CONFLICT, $domainException->getCode());
        }
        Event::assertNotDispatched(SessionRevoked::class);

        $trip->update(['state_id' => State::FINISHED]);
        app(ShiftService::class)->toggleStatus($shiftId);

        Event::assertDispatched(SessionRevoked::class, 2);
    }

    public function test_deactivating_an_event_invalidates_cache_and_revokes_only_event_only_drivers(): void
    {
        Event::fake([SessionRevoked::class]);
        $eventOnlyDriver = $this->createOperatingDriver([], $this->outsideShiftWindow());
        $inShiftDriver = $this->createOperatingDriver();
        $event = $this->createActiveEventFor($eventOnlyDriver, $inShiftDriver);
        Cache::put(LocationService::ACTIVE_EVENT_VEHICLES_CACHE_KEY, ['stale'], 60);

        app(EventService::class)->updateEvent($event->id, ['is_active' => false]);

        $this->assertFalse(Cache::has(LocationService::ACTIVE_EVENT_VEHICLES_CACHE_KEY));
        Event::assertDispatched(SessionRevoked::class, 1);
        Event::assertDispatched(SessionRevoked::class, fn (SessionRevoked $event) => $event->userId === $eventOnlyDriver->id);
    }

    public function test_cache_of_the_access_check_is_forgotten_when_data_changes(): void
    {
        $driver = $this->createOperatingDriver();
        $this->actingAs($driver, 'api')->postJson(self::DRIVER_PROBE_ROUTE, self::DRIVER_PROBE_PAYLOAD)->assertOk();

        app(AssignmentService::class)->toggleStatus($driver->assignment->id);

        $this->actingAs($driver, 'api')->postJson(self::DRIVER_PROBE_ROUTE, self::DRIVER_PROBE_PAYLOAD)->assertStatus(403);
    }
}
