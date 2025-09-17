<?php

namespace App\Models;

use App\Models\Leave;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class LeaveType extends Model
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];

    /**
     * Get all of the comments for the LeaveType
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class, 'leave_type', 'id');
    }

    public function category()
    {
        return $this->belongsTo(LeaveCategory::class, 'category_id', 'id');
    }
}
