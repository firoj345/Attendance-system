<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RealTimeMessage implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;


    public string $title;
    public string $body;
    public string $created_at;
    public string $first_name;
    public string $last_name;


   public function __construct($title,$body,$date,$first_name,$last_name)
    {
      
        $this->title = $title;
        $this->body = $body;
        $this->created_at = $date;
        $this->first_name = $first_name;
        $this->last_name = $last_name;
    }
    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn()
    {
       return new Channel('events');
    }
}
