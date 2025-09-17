<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class DailyAutoLogoutReminder extends Model
{
        use HasFactory;
        protected $connection = "mongodb";
        protected $guarded = [];
        protected $collection = 'daily_auto_logout_reminders';
}
