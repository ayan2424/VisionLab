<?php

namespace App\Events;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class ChatMessageSent implements ShouldBroadcast
{
    public function __construct(
        public int $workspace_id, public int $id, public int $user_id,
        public string $user_name, public string $message,
    ) {}

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel('collab.ws-'.$this->workspace_id);
    }
}
