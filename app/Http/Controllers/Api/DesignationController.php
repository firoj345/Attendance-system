<?php

namespace App\Http\Controllers\Api;

use App\Models\Designation;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class DesignationController extends Controller
{


    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $tenantId = auth('api')->user()->tenant_id;
        $designations =  Designation::orderBy('name', 'asc')->where('tenant_id',$tenantId)->get();
        return $this->successResponse($designations, 'All Designations fetched', 200);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        $designation_name = $request->designation_name ?? '';

        if($designation_name == ''){
            return response()->json([
                'error_msg' => "Please enter a valid designation name!",
                'status' => false
            ], 422);
        }

        $designation_name_ucwords = ucwords(trim($designation_name));

        // Check if designation already exists
        $exist = Designation::where('name', $designation_name_ucwords)->exists();

        if($exist){
            return response()->json([
                'error_msg' => "This designation name already exists!",
                'status' => false
            ], 422);
        }

        // Get the highest ID and increment
        $highestID = Designation::max('designation_id') ?? 0;
        $newId = (int)$highestID + 1;

        try {
            $designation = Designation::create([
                'designation_id' => $newId,
                'name' => $designation_name_ucwords,
            ]);

            return response()->json([
                'status' => true,
                'message' => "Designation added successfully",
                'data' => [
                    'id' => $designation->designation_id,
                    'name' => $designation->name
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => "Failed to add designation: " . $e->getMessage(),
            ], 500);
        }

    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
