<?php

namespace Tests\Feature;

use App\Models\State;
use App\Models\Trip;
use App\Models\TripPassenger;
use Illuminate\Console\Scheduling\Schedule;
use Tests\DatabaseTestCase;

class ExpiredTripsCommandTest extends DatabaseTestCase
{
    private const EXPIRED_AGE_MINUTES = 2;

    public function test_expired_request_is_cancelled_and_recreated_for_the_same_passenger(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $expiredTrip = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subMinutes(self::EXPIRED_AGE_MINUTES),
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::CANCELLED, $expiredTrip->fresh()->state_id);

        $recreatedTrip = Trip::where('id', '!=', $expiredTrip->id)->firstOrFail();
        $this->assertSame(State::REQUESTED, $recreatedTrip->state_id);
        $this->assertSame(1, $recreatedTrip->request_attempt);
        $this->assertSame($expiredTrip->origin_address, $recreatedTrip->origin_address);
        $this->assertTrue($recreatedTrip->passengers()->where('users.id', $passenger->id)->exists());
    }

    public function test_recent_requests_are_left_alone(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $recentTrip = $this->createTripWithPassenger($passenger);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(State::REQUESTED, $recentTrip->fresh()->state_id);
        $this->assertSame(1, Trip::count());
    }

    public function test_cancelled_passenger_row_is_not_left_active(): void
    {
        $passenger = $this->createUserWithRole('pasajero');
        $expiredTrip = $this->createTripWithPassenger($passenger, State::REQUESTED, [
            'created_at' => now()->subMinutes(self::EXPIRED_AGE_MINUTES),
        ]);

        $this->artisan('trips:cancel-expired')->assertExitCode(0);

        $this->assertSame(
            TripPassenger::STATUS_CANCELLED,
            $expiredTrip->tripPassengers()->where('passenger_id', $passenger->id)->value('status')
        );
    }

    public function test_command_is_scheduled_every_minute(): void
    {
        $scheduledEvent = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'trips:cancel-expired'));

        $this->assertNotNull($scheduledEvent);
        $this->assertSame('* * * * *', $scheduledEvent->expression);
    }
}
