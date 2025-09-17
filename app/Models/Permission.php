<?php

namespace App\Models;

use App\Models\Role;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Permission extends Model
{
    use HasFactory;

    protected $connection = 'mongodb';
    protected $guarded = [];
    protected $collection = 'permissions';



  public function roles()
    {
        return $this->belongsToMany(Role::class ,'permissions', '_id', );
    }

  
}
