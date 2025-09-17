<?php

namespace App\Models;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BreakType extends Model
{
    use HasFactory;
    protected $connection ="mongodb";
    protected $collection = 'break_types';
    protected $guarded = [];
}
