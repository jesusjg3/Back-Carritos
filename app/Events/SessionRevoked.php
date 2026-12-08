<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class SessionRevoked implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const EVENT_NAME = 'SessionRevoked';

    public function __construct(
        public readonly int $userId,
        public readonly string $code,
        public readonly string $message
    ) {
    }

    public function broadcastWith(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("user.{$this->userId}");
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }
}
