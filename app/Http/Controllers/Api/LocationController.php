<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use App\Models\Location;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
         try {
            $user = Auth::user();
            $tenantId = $user->tenant_id ?? null;
            
            if (!$tenantId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant not found for user',
                    'data' => []
                ], 400);
            }
            $locations = Location::where('tenant_id', $tenantId)
                               ->orderBy('created_at', 'desc')
                               ->get();
            return $this->successResponse($locations, 'Locations fetched successfully',200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching locations',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
          try {
            $validator = Validator::make($request->all(), [
                'name' => 'nullable|string|max:255',
                'address' => 'required|string|max:500',
                'state' => 'required|string|max:255',
                'city' => 'required|string|max:255',
                'country' => 'required|string|max:255',
                'zip_code' => 'required|string|max:255',
            ]);

            if ($validator->fails()) {
              return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            $user = Auth::user();
            $tenantId = $user->tenant_id;

            $existingLocation = Location::where('tenant_id', $tenantId)
                                      ->where('name', $request->name)
                                      ->first();
            if ($existingLocation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Location with this name already exists'
                ], 409);
            }

            $location = Location::create([
                'name' => $request->name,
                'address' => $request->address,
                'state' => $request->state,
                'city' => $request->city,
                'country' => $request->country,
                'zip_code' => $request->zip_code,
                'tenant_id' => $tenantId,
            ]);
            return $this->successResponse($location, 'Location created successfully', 201);

        } catch (\Exception $e) {
          return response()->json([
                'success' => false,
                'message' => 'Error fetching location',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
        /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $user = Auth::user();
            $tenantId = $user->tenant_id;
            
            if (!$tenantId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant not found for user',
                    'data' => []
                ], 400);
            }

            $location = Location::where('_id', $id)
                              ->where('tenant_id', $tenantId)
                              ->first();

            if (!$location) {
                return response()->json([
                    'success' => false,
                    'message' => 'Location not found'
                ], 404);
            }

            return $this->successResponse($location, 'Location fetched successfully', 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching location',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Update the specified resource in storage.
     */
       /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'name' => 'nullable|string|max:255',
                'address' => 'required|string|max:500',
                'state' => 'required|string|max:255',
                'city' => 'required|string|max:255',
                'country' => 'required|string|max:255',
                'zip_code' => 'required|string|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = Auth::user();
            $tenantId = $user->tenant_id ?? null;
            
            if (!$tenantId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant not found for user',
                    'data' => []
                ], 400);
            }

            $location = Location::where('_id', $id)
                              ->where('tenant_id', $tenantId)
                              ->first();

            if (!$location) {
                return response()->json([
                    'success' => false,
                    'message' => 'Location not found'
                ], 404);
            }

            if ($request->name) {
                $existingLocation = Location::where('tenant_id', $tenantId)
                                          ->where('name', $request->name)
                                          ->where('_id', '!=', $id)
                                          ->first();
                if ($existingLocation) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Location with this name already exists'
                    ], 409);
                }
            }
            $location->update([
                'name' => $request->name,
                'address' => $request->address,
                'state' => $request->state,
                'city' => $request->city,
                'country' => $request->country,
                'zip_code' => $request->zip_code,
            ]);

            return $this->successResponse($location, 'Location updated successfully', 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating location',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
     try {
        $user = Auth::user();
        $tenantId = $user->tenant_id ;

        $location = Location::where('_id', $id)
                            ->where('tenant_id', $tenantId)
                            ->first();

        if (!$location) {
            return response()->json([
                'success' => false,
                'message' => 'Location not found'
            ], 404);

            return $this->errorResponse('Location not found', 404);
        }

        // 🚨 Hard delete the location
        $location->delete();

        return $this->successResponse('Location deleted successfully', 200);

    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Error deleting location',
            'error'   => $e->getMessage()
        ], 500);
    }
    }
}
