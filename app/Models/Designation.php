<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Designation extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'designations';
    protected $guarded = [];



    public function profile()
    {
        return $this->hasMany(Employee::class, 'designation','designation_id');
    }
}
