<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class Holiday extends Model
{
    use HasFactory;

    protected $connection = "mongodb";
    protected $guarded = [];
    protected $casts = [
        'created_at' => 'datetime:F d, Y h:i:s A',
    ];



    // public function user()
    // {
    //     return $this->belongsTo(User::class, 'user_id', '_id');
    // }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', '_id');
    }

    public function holiday_session()
    {
        return $this->belongsTo(HolidaySession::class, 'holiday_session_id', '_id');
    }
}
