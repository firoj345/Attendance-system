<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Model as Eloquent;

class CustomShift extends Eloquent
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'custom_shifts';
    protected $guarded = [];

    public function getShiftType(){
        return $this->belongsTo(ShiftType::class,'shift_type_id','id');
    }
}
