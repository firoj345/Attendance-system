<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class Location extends Model
{
      use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'locations';
     protected $guarded = [];
}
