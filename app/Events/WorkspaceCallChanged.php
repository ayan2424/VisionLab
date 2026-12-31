<?php

namespace App\Events;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class WorkspaceCallChanged implements ShouldBroadcast
{
    public function __construct(
        public int $workspaceId,
        public string $workspaceSlug,
        public int $starterId,
        public string $starterName,
        public bool $active,
    ) {}

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel('collab.ws-'.$this->workspaceId);
    }

    public function broadcastAs(): string
    {
        return $this->active ? 'video.started' : 'video.ended';
    }
}
