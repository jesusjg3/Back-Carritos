<?php

namespace App\Events;

use App\Models\Trip;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PassengerCancelledTrip implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $trip;
    public $passengerId;
    public $reason;
    public $notifyPassenger;

    public function __construct(Trip $trip, int $passengerId, ?string $reason = null, bool $notifyPassenger = true)
    {
        $this->trip = $trip;
        $this->passengerId = $passengerId;
        $this->reason = $reason;
        $this->notifyPassenger = $notifyPassenger;
    }

    public function broadcastWith()
    {
        return [
            'trip_id' => $this->trip->id,
            'passenger_id' => $this->passengerId,
            'reason' => $this->reason,
            'trip' => [
                'id' => $this->trip->id,
                'state_id' => $this->trip->state_id,
                'driver_id' => $this->trip->driver_id,
            ],
        ];
    }

    public function broadcastOn()
    {
        $channels = [new PrivateChannel('driver.' . $this->trip->driver_id)];
        // The passenger's app reads this event as "the driver removed you", so a self-cancel must not reach it.
        if ($this->notifyPassenger) {
            $channels[] = new PrivateChannel('passenger.' . $this->passengerId);
        }

        return $channels;
    }

    public function broadcastAs()
    {
        return 'PassengerCancelledTrip';
    }
}
