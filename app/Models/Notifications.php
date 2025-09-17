<?php

namespace App\Models;
use Illuminate\Support\Facades\Log;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class Notifications extends Model
{

     use HasFactory;
    protected $connection = "mongodb";
    protected $guarded = [];
    protected $collection = 'notifications'; 

 protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            if (isset($model->id) || isset($model->_id)) {
                unset($model->id);
                unset($model->_id);
            }
        });
    }
    public function notifiable()
       {
        return $this->morphTo();
      }
}
