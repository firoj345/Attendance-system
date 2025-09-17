<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;


class LeaveCategory extends Model
{
     use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];

    public function types()
    {
        return $this->hasMany(LeaveType::class, 'category_id','id');
    }
}
