<?php

namespace App\Services;

use App\Models\User;
use App\Models\Role;
use App\Models\Permission;
use Illuminate\Support\Collection;

class RolePermissionService
{
    protected $allPermissions;
    protected $roles;

    public function __construct()
    {
        // Load once per request
        $this->allPermissions = Permission::all()->keyBy('_id');
        $this->roles = Role::all()->keyBy('role_id');
    }

    /**
     * Get all permissions
     */
    public function getAllPermissions(): Collection
    {
        return $this->allPermissions;
    }

    public function userHasPermission(User $user, string $slug): bool
        {
            $role = $this->roles->get($user->role_id);
            if (!$role || !is_array($role->permissions)) {
                return false;
            }
            $permissionId = $this->allPermissions->firstWhere('slug', $slug)->_id ?? null;
            return in_array($permissionId, $role->permissions);
        }

    public function userHasAllPermissions(User $user): bool
    {
        $role = $this->roles->get($user->role_id);
        if (!$role || !is_array($role->permissions)) {
            return false;
        }
        return array_diff($this->allPermissions->pluck('id')->toArray(), $role->permissions) === [];
    }
    

    public function getUsersWithPermission(string $slug)
    {
        $permissionId = $this->allPermissions->firstWhere('slug', $slug)->_id ?? null;
        if (!$permissionId) {
            return collect();
        }
        return User::whereHas('role', function ($q) use ($permissionId) {
            $q->where('permissions', 'all', [$permissionId]);
        })->get();
    }
    public function getUsersWithAllPermissions()
    {
        $allPermissionIds = $this->allPermissions->pluck('_id')->toArray();

        // Find roles that have all permissions
        $roleIdsWithAllPermissions = $this->roles->filter(function ($role) use ($allPermissionIds) {
            if (!is_array($role->permissions)) {
                return false;
            }
            return empty(array_diff($allPermissionIds, $role->permissions));
        })->pluck('role_id')->toArray();

        // Find users with those role IDs
        return User::whereIn('role_id', $roleIdsWithAllPermissions)->get();
    }
}
