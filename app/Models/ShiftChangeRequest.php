<?php

namespace App\Models;

use Carbon\Carbon;
use App\Models\Notifications;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
class ShiftChangeRequest extends Model
{
    use HasFactory;
    use SoftDeletes;
    protected $connection ="mongodb";
    protected $guarded = [];


    // protected $dates = ['start_date','end_date'];

    protected $casts = [
        'start_date' => 'datetime:d-m-Y',
        'end_date' => 'datetime:d-m-Y',
        'created_at' => 'datetime:d-m-Y',
    ];

   
    public function getCreatedAtAttribute($date)
    {
        return Carbon::parse($date)->setTimezone('Asia/Kolkata')->format('d-m-Y H:i:s');
    }

    public function user()
    {
        return $this->belongsTo(User::class,'user_id','_id');
    }

    public function getFilesAttribute($value)
    {
        if (is_array($value)) {
            return array_map(fn($file) => url($file), $value);
        }
        return $value ? url($value) : null;
    }


    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function notifications()
    {
        return $this->morphMany(Notifications::class, 'notifiable');
    }
    public function status()
    {
        return $this->belongsTo(LeaveStatus::class,'leave_status','lsid');
    }



    public function routeNotificationForDatabase()
    {
        return $this->user_id;
    }
}
