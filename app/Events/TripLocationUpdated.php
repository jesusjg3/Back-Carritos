<?php

namespace App\Events;

use App\Models\Trip;
use App\Support\TripPassengerPayload;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TripLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $driverId;
    public float $latitude;
    public float $longitude;
    public string $status; // 'accepted' (Phase 1) or 'started' (Phase 2)

    public function __construct(public Trip $trip, int $driverId, float $latitude, float $longitude, string $status)
    {
        $this->driverId = $driverId;
        $this->latitude = $latitude;
        $this->longitude = $longitude;
        $this->status = $status;
    }

    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('trip.' . $this->trip->id)];

        foreach ($this->trip->loadMissing('passengers')->passengers as $passenger) {
            $channels[] = new PrivateChannel('passenger.' . $passenger->id);
        }

        return $channels;
    }

    public function broadcastWith(): array
    {
        return [
            'trip_id' => $this->trip->id,
            'driver_id' => $this->driverId,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'status' => $this->status,
            'timestamp' => now()->toISOString(),
            'passengers' => TripPassengerPayload::forRiders($this->trip->loadMissing('passengers')->passengers),
        ];
    }

    public function broadcastAs(): string
    {
        return 'TripLocationUpdated';
    }
}
