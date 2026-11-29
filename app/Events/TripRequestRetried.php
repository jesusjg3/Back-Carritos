<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the passenger's app that the server re-sent their unanswered request. A retry creates a new trip
 * with a new id, so without this the app would keep showing (and trying to cancel) the superseded one.
 */
class TripRequestRetried implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const EVENT_NAME = 'TripRequestRetried';

    public function __construct(
        public readonly int $tripId,
        public readonly int $passengerId,
        public readonly int $attemptNumber
    ) {
    }

    public function broadcastWith(): array
    {
        return ['trip_id' => $this->tripId, 'attempt' => $this->attemptNumber];
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("passenger.{$this->passengerId}");
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }
}
