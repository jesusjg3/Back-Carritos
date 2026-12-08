<?php

namespace Tests\Feature;

use App\Events\TripAccepted;
use App\Events\TripLocationUpdated;
use App\Events\TripStarted;
use App\Models\State;
use App\Models\TripPassenger;
use Tests\DatabaseTestCase;

class BroadcastPayloadTest extends DatabaseTestCase
{
    private const SECRET_PHONE = '0991234567';
    private const SECRET_PICKUP = 'Calle Secreta 123';

    private function sharedTrip()
    {
        $driver = $this->createUserWithRole('conductor');
        $coRider = $this->createUserWithRole('pasajero', ['phone' => self::SECRET_PHONE]);
        $cancelledRider = $this->createUserWithRole('pasajero', ['name' => 'Cancelled Rider']);

        $trip = $this->createTripWithPassenger($coRider, State::STARTED, ['driver_id' => $driver->id]);
        $trip->tripPassengers()->update(['pickup_address' => self::SECRET_PICKUP]);
        $trip->tripPassengers()->create(['passenger_id' => $cancelledRider->id, 'status' => TripPassenger::STATUS_CANCELLED]);

        return $trip->load(['passengers', 'driver', 'state']);
    }

    public function test_rider_events_do_not_expose_phone_pickup_email_or_cancelled_passengers(): void
    {
        $trip = $this->sharedTrip();

        $payloads = [
            (new TripAccepted($trip))->broadcastWith(),
            (new TripStarted($trip))->broadcastWith(),
            (new TripLocationUpdated($trip, $trip->driver_id, -0.95, -80.74, 'started'))->broadcastWith(),
        ];

        foreach ($payloads as $payload) {
            $encodedPayload = json_encode($payload);
            $this->assertStringNotContainsString(self::SECRET_PHONE, $encodedPayload);
            $this->assertStringNotContainsString(self::SECRET_PICKUP, $encodedPayload);
            $this->assertStringNotContainsString($trip->driver->email, $encodedPayload);
            $this->assertStringNotContainsString('Cancelled Rider', $encodedPayload);
        }
    }
}
