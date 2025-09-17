<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;
use App\Models\User;
class AttendanceHoursSummary extends Model
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'attendance_hours_summaries';
    protected $guarded = [];
    protected $dates = ['date', 'created_at', 'updated_at'];
    protected $casts = [
        'date' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
    public function user(){
        return $this->belongsTo(User::class,'user_id','_id');
    }
}
