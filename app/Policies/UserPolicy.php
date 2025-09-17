<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user)
    {
        return in_array($user->role_id, [1, 2, 3, 4]); 
    }

    public function create(User $user)
    {
        return in_array($user->role_id, [1, 2, 3, 4]); 
    }

    public function update(User $user, User $model)
    {
        return $user->role_id < $model->role_id; 
    }

    public function delete(User $user, User $model)
    {
        return $user->role_id <= 2; 
    }
}
