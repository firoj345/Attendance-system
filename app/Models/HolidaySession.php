<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class HolidaySession extends Model
{
    use HasFactory;

    protected $connection = "mongodb";
    protected $guarded = [];

    public function holidays()
    {
        return $this->hasMany(Holiday::class, 'holiday_session_id', '_id');
    }
}
