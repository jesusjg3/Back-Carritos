<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class TripExpired implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const EVENT_NAME = 'TripExpired';
    public const MESSAGE = 'Tu solicitud expiró porque ningún conductor la aceptó.';

    public function __construct(public readonly int $tripId, public readonly int $passengerId)
    {
    }

    public function broadcastWith(): array
    {
        return ['trip_id' => $this->tripId, 'message' => self::MESSAGE];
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
