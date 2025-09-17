<?php

namespace App\Events;

use Illuminate\Support\Facades\Log;
use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class RealTimeMessageNotification implements ShouldBroadcast
{
     use Dispatchable, InteractsWithSockets, SerializesModels;



    public string $message;
    public string $notify_type;
    public string $notify_type_details_id;
    public string $created_at;

    public function __construct(string $message,string $notify_type,string $notify_type_details_id,string $created_at)
    {
       
        $this->message = $message;
        $this->notify_type = $notify_type;
        $this->notify_type_details_id = $notify_type_details_id;
        $this->created_at = $created_at;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('events');
    }

     public function broadcastAs(): string
    {
        return 'real-time-notification';
    }
}