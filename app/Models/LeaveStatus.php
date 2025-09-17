<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;


class LeaveStatus extends Model
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];

    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class, 'leave_status', 'id');
    }
    public function shiftchanges(): HasMany
    {
        return $this->hasMany(ShiftChangeRequest::class, 'leave_status', 'lsid');
    }
}
