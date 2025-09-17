<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class ManageShift extends Model
{
     use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'manage_shifts';
    protected $guarded = [];
}
