<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
 use Illuminate\Database\Eloquent\Factories\HasFactory;
class DailyUpdate extends Model
{
      use HasFactory;
    protected $connection ="mongodb";
    protected $fillable = ['user_id', 'work_summary','task_links','tenant_id', 'date','selected','needed','value','files','modified_status','date'];
  

        protected $casts = [
            'date' => 'datetime:d M Y',
        ];


       public function user(){
            return $this->belongsTo(User::class,'user_id','_id');
        }

        public function getFilesAttribute($value)
        {
            if (is_array($value)) {
                return array_map(fn($file) => url($file), $value);
            }
            return $value ? url($value) : null;
        }
 

        public function comments()
        { 
            return $this->morphMany(Comment::class, 'commentable');
        }

        public function notifications()
            {
                return $this->morphMany(Notifications::class, 'notifiable');
            }
}
