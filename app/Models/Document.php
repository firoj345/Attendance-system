<?php

namespace App\Models;

use App\Models\User;
use MongoDB\Laravel\Eloquent\Model;

class Document extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'documents';
    protected $guarded = [];

      public function user(){
        return $this->belongsTo(User::class,'user_id','_id');
     }

    public function getFilesAttribute($value)
    {
        return  $value ? url($value) : null;
    }
}
