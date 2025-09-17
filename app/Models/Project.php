<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Project extends Model
{
     use HasFactory;
    use SoftDeletes;
    protected $connection ="mongodb";
    protected $guarded = [];

    public function members()
    {
        return $this->hasMany(ProjectMember::class)->whereNull('end_date');
    }

    public function managers()
    {
        return $this->hasMany(ProjectManager::class);
    }

    // public function milestones()
    // {
    //     return $this->hasMany(ProjectMilestone::class);
    // }
}
