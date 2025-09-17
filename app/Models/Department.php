<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Department extends Model
{
     protected $connection = 'mongodb';
     protected $collection = 'departments';
     protected $guarded = [];
     public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the users for the department.
     */
public function users()
{
    return $this->hasMany(User::class, 'tenant_id', 'tenant_id'); // based on tenant
}
 public function employees()
    {
        return $this->hasMany(Employee::class, 'department_id', '_id');
    }


}
