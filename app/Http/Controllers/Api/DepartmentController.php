<?php

namespace App\Http\Controllers\Api;

use App\Models\Department;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\DepartmentRequest;

class DepartmentController extends Controller
{
    public function create(DepartmentRequest $request){
        $data = $request->validated();
        $department = Department::create($data);
        return response()->json($department, 201);
    }

    public function fetchAllDepartments(){
        $tenantId = auth('api')->user()->tenant_id;
       $departments = Department::where('tenant_id', $tenantId)
                               ->orderBy('name', 'asc')
                               ->get();
        return $this->successResponse($departments, 'All Departments Fetched', 200);
    }
}
