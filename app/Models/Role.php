<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Role extends Model
{
    use HasFactory;

    protected $connection = 'mongodb';
    protected $guarded = [];



    public function users()
    {
        // Users reference roles via the numeric/string field "role_id" which maps to roles.role_id
        return $this->hasMany(User::class, 'role_id', 'role_id');
    }

    public function getPermissions()
    {
        return $this->belongsToMany(Permission::class);
    }





    /**
     * Sync permissions for this role
     */
    public function syncPermissions($permissions)
    {
        $ids = [];  // use another variable

        foreach ($permissions as $permission) {
            if (is_string($permission)) {
                $perm = Permission::where('name', $permission)->first();
                if ($perm) {
                    $ids[] = $perm->id;
                }
            } elseif (is_numeric($permission) || (is_string($permission) && strlen($permission) === 24)) {
                $ids[] = $permission;
            }
        }
        return $this->permissions()->sync($ids);
    }
}
