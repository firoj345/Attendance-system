<?php

namespace App\Models;

use Carbon\Carbon;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\LeaveType;
use App\Models\Comment;
use App\Models\Notifications;

class Leave extends Model
{
    use HasFactory;
    use SoftDeletes;
    protected $connection = "mongodb";
    protected $guarded = [];


    // protected $dates = ['start_date','end_date'];

    protected $casts = [
        'start_date' => 'datetime:d-m-Y',
        'end_date' => 'datetime:d-m-Y',
        // 'created_at' => 'datetime:d-m-Y:H:i:s',
        'total_days' => 'float',
        // 'details' => 'array',
        // // 'files' => 'array',
    ];

    public function getCreatedAtAttribute($value)
    {
        return Carbon::parse($value)->setTimezone('Asia/Kolkata')->format('d-m-Y H:i:s');
    }

    public function getLeaveTypeNameAttribute()
    {
        return LeaveType::where('id', $this->leave_type)->value('full_name');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', '_id');
    }

    // public function approvedBy()
    // {
    //     return $this->belongsTo(User::class, 'approved_by', '_id');
    // }
    // public function rejectedBy()
    // {
    //     return $this->belongsTo(User::class, 'rejected_by', '_id');
    // }

    public function status()
    {
        return $this->belongsTo(LeaveStatus::class, 'leave_status', 'lsid');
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


    public function routeNotificationForDatabase()
    {
        return $this->user_id;
    }
}
