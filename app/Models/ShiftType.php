<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Model as Eloquent;
use App\Models\Employee;



class ShiftType extends Eloquent
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];


    public function profile()
    {
        return $this->hasMany(Employee::class, 'shift','id');
    }

}
