<?php

namespace App\Models;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\User;
use MongoDB\Laravel\Eloquent\Model;
use App\Models\Designation;
use App\Models\ShiftType;
use App\Models\WorkMode;
class Employee extends Model
{
     use HasFactory;
    protected $connection = 'mongodb';
    protected $collection = 'employees';
    protected $guarded = [];

    // protected $dates = ['joining_date','anniversary','dob'];

    protected $casts = [
        'joining_date' => 'datetime:d-m-Y',
        'anniversary' => 'datetime:d-m-Y',
        'dob' => 'datetime:d-m-Y',
    ];

    public function user()
    {
        return $this->belongsTo(User::class,'user_id','_id');
    }

    public function reporterDetails(){
        return $this->belongsTo(User::class,'reporter','_id');
    }


     public function department()
        {
            return $this->belongsTo(Department::class, 'department_id','_id');
        }



    // public function getReporters()
    //     {
    //         return User::whereIn('_id', $this->reporter ?? [])->where('role_id', 4)->get();
    //     }

    public function getDesignation(){

        return $this->belongsTo(Designation::class, 'designation','designation_id');

    }

    public function getShift(){
        return $this->belongsTo(ShiftType::class, 'shift','_id');

    }

    public function getModeType(){

        return $this->belongsTo(WorkMode::class, 'work_mode','modeid');

    }

    public function leaves(){
        return $this->hasMany(Leave::class,'user_id','user_id');
    }
}
