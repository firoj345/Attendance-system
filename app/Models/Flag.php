<?php

namespace App\Models;

// use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\User;
class Flag extends Model
{
     use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'flags';
    protected $guarded = [];
    protected $dates = ['date'];

    
   public function user(){
        return $this->belongsTo(User::class,'user_id','_id');
    }
}
