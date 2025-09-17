<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class Increment extends Model
{
      use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'increments';
    protected $primaryKey = '_id';
    protected $keyType = 'string';
    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function profile(){
        return $this->belongsTo(Employee::class, 'user_id', 'user_id');
      }


    protected $casts = [
        'next_increment_date' => 'date',
        'last_increment_date' => 'date',
        'nr_end_date' => 'date',
        'postponed_until' => 'date',
    ];
}
