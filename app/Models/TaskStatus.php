<?php

namespace App\Models;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class TaskStatus extends Model
{
   use HasFactory;
    protected $connection ="mongodb";
    protected $guarded = [];
}
