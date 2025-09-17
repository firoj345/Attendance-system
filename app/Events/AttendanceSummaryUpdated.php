<?php

namespace App\Events;

use Illuminate\Support\Facades\Log;
use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class AttendanceSummaryUpdated
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $userId;
    public $status;
    public $session_hours;
    public $working_hours;
    public $break_hours;
    public $rest_room_hours;
    /**
     * Create a new event instance.
     */
    public function __construct($userId, $status, $session_hours, $working_hours, $break_hours, $rest_room_hours)
    {
        $this->userId = $userId;
        $this->status = $status;
        $this->session_hours = $session_hours;
        $this->working_hours = $working_hours;
        $this->break_hours = $break_hours;
        $this->rest_room_hours = $rest_room_hours;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
   public function broadcastOn(): Channel
    {
        return new Channel("attendance.{$this->userId}");
    }

      public function broadcastAs(): string
    {
        return 'attendance.status.updated';
    }
}
