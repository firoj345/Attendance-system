<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BroadCast extends Model
{
    use HasFactory;
    protected $connection = 'mongodb';

    protected $guarded = [];


    public function user(){
        return $this->belongsTo(User::class,'user_id','_id');
    }
    public const STATUS_DRAFT     = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENT      = 'sent';
    public const STATUS_FAILED    = 'failed';
}
