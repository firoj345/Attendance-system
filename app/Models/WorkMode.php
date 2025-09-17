<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Model as Eloquent;
use App\Models\Employee;


class WorkMode extends Eloquent
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];

    public function profile()
    {
        return $this->hasMany(Employee::class, 'work_mode','id');
    }

}
