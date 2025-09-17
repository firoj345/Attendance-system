<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class YearlyLeaveBalanceResetReminder extends Model
{
    use HasFactory;
    protected $fillable = [
        'user_id',
        'date',
        'message',
    ];
}
