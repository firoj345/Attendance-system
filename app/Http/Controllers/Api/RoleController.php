<?php

namespace App\Http\Controllers\Api;

use App\Models\Role;
use App\Models\User;
use App\Models\Permission;
use MongoDB\Driver\Cursor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

class RoleController extends Controller
{
    /**
     * Display a listing of roles
     */
    public function index()
    {
        $tenantId = Auth::user()->tenant_id;
        $roles = Role::whereNotIn('role_id',[1,2])->where('tenant_id', $tenantId)->select('role_id', 'name', 'id', 'color', 'access_level')->get();
        return $this->successResponse($roles, 'Roles retrieved successfully.', 200);
    }


    public function store(Request $request)
    {
        $tenantId = Auth::user()->tenant_id;
        $validated = $request->validate([
            'name' => 'required|string',
            'color' => 'nullable|string',
            'access_level' => 'required|in:full,readonly,custom',
            'description' => 'nullable|string',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        try {
            $lastRole = Role::orderBy('role_id', 'desc')->first();
            $nextRoleId = $lastRole ? $lastRole->role_id + 1 : 1;
            $role = Role::create([
                'role_id' => $nextRoleId,
                'tenant_id' => $tenantId,
                'name' => $validated['name'],
                'color' => $validated['color'] ?? '',
                'access_level' => $validated['access_level'],
                'description' => $validated['description'] ?? null,
            ]);

            if ($validated['access_level'] === 'full') {
                $role->permissions = Permission::pluck('id')->toArray();
            } elseif ($validated['access_level'] === 'readonly') {
                $role->permissions = Permission::where('slug', 'like', 'view_%')->pluck('id')->toArray();
            } elseif ($validated['access_level'] === 'custom') {
                $role->permissions = $validated['permissions'] ?? [];
            }

            $role->save();
            return $this->successResponse($role, 'Role created successfully.', 201);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }



    public function getRoleSummary()
    {
        try {
            $tenantId = Auth::user()->tenant_id;

            $roles = Role::whereNotIn('role_id',[1,2])->raw(function ($collection) use ($tenantId) {
                return $collection->aggregate([
                    [
                        '$match' => [
                            'tenant_id' => $tenantId,
                            'role_id' => ['$nin' => [1, 2]]
                        ]
                    ],
                    [
                        '$lookup' => [
                            'from' => 'users',
                            'localField' => 'role_id',
                            'foreignField' => 'role_id',
                            'as' => 'user_data'
                        ]
                    ],
                    [
                        '$addFields' => [
                            'users_assigned' => ['$size' => '$user_data']
                        ]
                    ],
                    [
                        '$project' => [
                            '_id' => 1,
                            'role_id' => 1,
                            'name' => 1,
                            'description' => 1,
                            'access_level' => 1,
                            'color' => 1,
                            'users_assigned' => 1,
                        ]
                    ]
                ]);
            })->toArray();

            return $this->successResponse($roles, 'Roles retrieved successfully.', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to retrieve role summary', 500, $e->getMessage());
        }
    }



    /**
     * Display the specified role
     */
   public function show($id)
{
    try {
        $tenantId = Auth::user()->tenant_id;
        $role = Role::where('tenant_id',$tenantId)->findOrFail($id);
        $data = [
            'id' => $role->id,
            'name' => $role->name,
            'color' => $role->color,
            'access_level' => $role->access_level,
            'description' => $role->description,
            'permissions' => $role->permissions ?? [],
        ];

            return $this->successResponse($data, 'Role fetched successfully.');
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to fetch role details.', 500, $e->getMessage());
        }
    }


    /**
     * Update the specified role
     */
    public function update(Request $request, $id)
  {
        $tenantId = Auth::user()->tenant_id;
        $validated = $request->validate([
            'name' => 'required|string',
            'color' => 'nullable|string',
            'access_level' => 'required|in:full,readonly,custom',
            'description' => 'nullable|string',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        try {
            $role = Role::where('tenant_id', $tenantId)->findOrFail($id);

            $role->update([
                'name' => $validated['name'],
                'color' => $validated['color'] ?? '',
                'access_level' => $validated['access_level'],
                'description' => $validated['description'] ?? null,
            ]);

            // Update permissions based on access_level
            if ($validated['access_level'] === 'full') {
                $permissions = Permission::pluck('id')->toArray();
            } elseif ($validated['access_level'] === 'readonly') {
                $permissions = Permission::where('slug', 'like', 'view_%')->pluck('id')->toArray();
            } elseif ($validated['access_level'] === 'custom') {
                $permissions = $validated['permissions'] ?? [];
            } else {
                $permissions = [];
            }

            $role->permissions = $permissions;
            $role->save();

            return $this->successResponse($role, 'Role updated successfully.', 200);
        } catch (\Exception $e) {

            return $this->errorResponse('Failed to update role summary', 500, $e->getMessage());
        }
    }


    /**
     * Remove the specified role
     */
    public function destroy($id)
    {
        $tenantId = Auth::user()->tenant_id;
        try {
            $role = Role::where('tenant_id', $tenantId)->findOrFail($id);
            $role->delete();

            return $this->successResponse(null, 'Role deleted successfully.');
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to delete role.', 500, $e->getMessage());
        }
    }


    /**
     * Get all permissions
     */

    /**
     * Assign permissions to role
     */
    public function assignPermissions(Request $request, Role $role)
    {
        $request->validate([
            'permissions' => 'required|array',
            'permissions.*' => 'exists:permissions,name'
        ]);

        $role->syncPermissions($request->permissions);

        return response()->json([
            'success' => true,
            'message' => 'Permissions assigned successfully',
            'data' => $role->load('permissions')
        ]);
    }

    /**
     * Get user's current role and permissions
     */
    // public function currentUser()
    // {
    //     $user = Auth::user();

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'user' => $user,
    //             'role' => $user->role,
    //             'permissions' => $user->getAllPermissions()
    //         ]
    //     ]);
    // }
    public function getPermission()
    {
        try {
            $permissions = Permission::select('id', 'name', 'description', 'slug', 'group')
                ->get()
                ->groupBy('group');
            return $this->successResponse($permissions, 'Permissions retrieved successfully.', 200);
        } catch (\Exception $e) {
            Log::info($e->getMessage());
        }
    }


    public function getCurrentUserPermissions()
    {
        $user = Auth::user();
        $role = $user->role;
        if (!$role || !is_array($role->permissions)) {
            return $this->errorResponse([], 'No permissions found.', 404);
        }

        $permissions = Permission::whereIn('_id', $role->permissions)
            ->select('id', 'name', 'description', 'slug')
            ->get();

        return $this->successResponse($permissions, 'User permissions retrieved successfully.', 200);
    }

    public function roleUsers(Request $request)
    {
        $search = $request->search ?? '';
        $search = preg_replace('/\s+/', ' ', $search);
        $search = trim($search);
        $search_arr = explode(' ', $search);
        $per_page = $request->per_page ?? 10;
        $tenantId = Auth::user()->tenant_id;
        $department = $request->department ?? '';
        try {
            $users = User::with(['role', 'profile.getDesignation', 'profile.department'])
                ->where('tenant_id', $tenantId)
                ->whereNotIn('role_id', [1, 2])
                ->when($search, function ($query) use ($search_arr) {
                    $query->where(function ($q) use ($search_arr) {
                        if (count($search_arr) === 2) {
                            $q->where('first_name', 'like', '%' . $search_arr[0] . '%')
                                ->where('last_name', 'like', '%' . $search_arr[1] . '%');
                        } else {
                            $q->where('first_name', 'like', '%' . $search_arr[0] . '%')
                                ->orWhere('last_name', 'like', '%' . $search_arr[0] . '%');
                        }
                    });
                })
                ->when($department, function ($query) use ($department) {
                    $query->whereHas('profile', function ($q) use ($department) {
                        $q->where('department_id', $department);
                    });
                })->orderBy('created_at', 'desc')
                ->paginate($per_page);

            $users->getCollection()->transform(function ($user) {
                return [
                    '_id'         => $user->id,
                    'user_name'   => trim($user->first_name . ' ' . $user->last_name),
                    'designation' => $user->profile->getDesignation->name ?? '',
                    'department'  => $user->profile->department->name ?? '',
                    'role_name'   => $user->role->name ?? '',
                    'photo'       => $user->profile->photo ?? '',
                ];
            });

            if ($request->user_id != '' && $request->new_role_id != '') {
                $validatedData = $request->validate([
                    'user_id'    => 'required|string',
                    'new_role_id' => 'required|integer'
                ]);
                $user = User::find($validatedData['user_id']);
                if ($user && $user->tenant_id == Auth::user()->tenant_id) {
                    $user->role_id = (int) $validatedData['new_role_id'];
                    $user->save();
                } else {
                    return $this->errorResponse('User not found or unauthorized', 403);
                }
            }
            $data = pagination($users);
            return $this->successResponse([
                'data' => $data
            ], 'Role users retrieved and updated successfully.', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to retrieve role users.', 500, $e->getMessage());
        }
    }
}
