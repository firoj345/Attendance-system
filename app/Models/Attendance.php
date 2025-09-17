<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\User;

class Attendance extends Model
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];
    protected $collection = 'attendances';
    protected $dates = ['date'];

//    protected static function booted()
//     {
//         static::creating(function () {
//             $instance = new static;

//             $instance->getConnection()
//                 ->getMongoDB()
//                 ->selectCollection($instance->getTable())
//                 ->createIndex(['user_id' => 1, 'tenant_id' => 1]);
//         });
//     }

    public function user(){
        return $this->belongsTo(User::class,'user_id','_id');
    }
}
