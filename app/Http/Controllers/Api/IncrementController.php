<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\Increment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

class IncrementController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */

     /**
 * @OA\Post(
 *     path="/api/increments",
 *     summary="Create a new increment",
 *     tags={"Increments"},
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\JsonContent(
 *             required={"user_id","last_increment_date","non_resignation_period"},
 *             @OA\Property(property="user_id", type="string"),
 *             @OA\Property(property="last_increment_date", type="string", format="date"),
 *             @OA\Property(property="non_resignation_period", type="integer")
 *         )
 *     ),
 *     @OA\Response(
 *         response=201,
 *         description="Increment created successfully"
 *     ),
 *     @OA\Response(
 *         response=422,
 *         description="Validation error"
 *     )
 * )
 */
    public function store(Request $request)
    {
        $request->validate([
            'user_id' => 'required|string',
            'last_increment_date' => 'required|date_format:Y-m-d',
            'non_resignation_period' => 'required|integer|min:1',
        ]);
        if (!\App\Models\User::where('_id', $request->user_id)->exists()) {
            return $this->errorResponse('The selected user id is invalid.',422);
        }

        if (Auth::user()->role_id >= 3 && Auth::user()->id == $request->user_id) {
            return $this->errorResponse('You are not allowed to add increment for yourself.',403);
        }
    $user = Auth::user();
    $newReqDate = Carbon::parse($request->last_increment_date)->startOfDay();
    $nextDay = Carbon::parse($request->last_increment_date)->addDay()->startOfDay();

        $duplicate = Increment::where('user_id', $user->id)
            ->where("tenant_id", $user->tenant_id)
            ->where('last_increment_date', '>=', $newReqDate)
            ->where('last_increment_date', '<', $nextDay)
            ->exists();
        if ($duplicate) {
            return $this->errorResponse('An increment with this date already exists for this user.',409);
        }

     $newIncrementDate = Carbon::createFromFormat('Y-m-d', $request->last_increment_date);
     $nextIncrementDate = $newIncrementDate->copy()->addMonths(6);
     $nonResignationPeriod = (int) $request->non_resignation_period;
     $nrEndDate = $newIncrementDate->copy()->addMonths($nonResignationPeriod);

    $increment = Increment::create([
        'user_id' => $request->user_id,
        'tenant_id' => $user->tenant_id,
        'increment_type' => 6,
        'last_increment_date' => $newIncrementDate,
        'next_increment_date' => $nextIncrementDate,
        'non_resignation_period' => $request->non_resignation_period,
        'nr_end_date' => $nrEndDate,
        'status' => 'active',
        'reminder_sent' => false,
    ]);
    $userIncrements = Increment::where('user_id', $user->id)->get();

    $latest = $userIncrements->sortByDesc(function($inc) {
        return $inc->last_increment_date;
    })->first();
    foreach ($userIncrements as $inc) {
        if ($inc->id === $latest->id) {
            $inc->update(['status' => 'active']);
        } else {
            $inc->update(['status' => 'completed', 'reminder_sent' => false]);
        }
    }

    return response()->json(['status'=>true,'data'=>$increment,'message' => 'Increment added successfully'], 201);

    return $this->successResponse($increment,'Increment added successfully', 201);
    }

/**
 * @OA\Get(
 *     path="/api/increments-reminder",
 *     summary="Get increment reminders",
 *     description="Returns a list of upcoming and/or pending increments. You can filter by bucket (all, upcoming, pending) and by month (YYYY-MM).",
 *     tags={"Increments"},
 *     @OA\Parameter(
 *         name="bucket",
 *         in="query",
 *         description="Filter by bucket: all, upcoming, or pending. If not set, both are returned.",
 *         required=false,
 *         @OA\Schema(type="string", enum={"all", "upcoming", "pending"})
 *     ),
 *     @OA\Parameter(
 *         name="month",
 *         in="query",
 *         description="Filter by month in format YYYY-MM (e.g., 2025-07).",
 *         required=false,
 *         @OA\Schema(type="string", pattern="^\d{4}-\d{2}$")
 *     ),
 *     @OA\Response(
 *         response=200,
 *         description="Successful response",
 *         @OA\JsonContent(
 *             type="object",
 *             @OA\Property(
 *                 property="upcoming",
 *                 type="array",
 *                 @OA\Items(
 *                     @OA\Property(property="_id", type="string"),
 *                     @OA\Property(property="user_name", type="string"),
 *                     @OA\Property(property="designation", type="string"),
 *                     @OA\Property(property="last_increment", type="string", example="02/02/2025"),
 *                     @OA\Property(property="next_increment", type="string", example="02/08/2025"),
 *                     @OA\Property(property="status", type="string", example="upcoming")
 *                 )
 *             ),
 *             @OA\Property(
 *                 property="pending",
 *                 type="array",
 *                 @OA\Items(
 *                     @OA\Property(property="_id", type="string"),
 *                     @OA\Property(property="user_name", type="string"),
 *                     @OA\Property(property="designation", type="string"),
 *                     @OA\Property(property="last_increment", type="string", example="02/01/2025"),
 *                     @OA\Property(property="next_increment", type="string", example="02/07/2025"),
 *                     @OA\Property(property="status", type="string", example="pending")
 *                 )
 *             )
 *         )
 *     )
 * )
 */
public function getIncrementReminders(Request $request)
{
        $user = Auth::user();
        $bucket  = $request->input('bucket', 'all');
        $month   = $request->input('month', Carbon::now()->format('Y-m'));
        $selected = $month
            ? Carbon::createFromFormat('Y-m', $month)->startOfMonth()
            : Carbon::now()->startOfMonth();

        $start = $selected->copy()->startOfMonth();
        $end   = $selected->copy()->endOfMonth();

        $today     = Carbon::now();  
        $oneMonth  = $today->copy()->addMonth();

        $base = Increment::with(['profile.getDesignation:designation_id,name', 'user'])->where('tenant_id',$user->tenant_id)->where('status', 'active');

        $buckets = [
            'upcoming' => clone $base,
            'pending'  => clone $base,
        ];
        $buckets['upcoming']->whereBetween('next_increment_date', [$today, $oneMonth]);
        $buckets['pending']->where('next_increment_date', '<=', $today);

         if ($bucket === 'upcoming') {
          $buckets['upcoming']->whereBetween('next_increment_date', [$start, $end]);
        } elseif ($bucket === 'pending' && $request->has('month')) {
           $buckets['pending']->whereBetween('next_increment_date', [$start, $end]);
        }
        $makeCard = function ($inc, $status) {
            return [
                '_id'        => (string) $inc->_id,
                'user_name'       => trim($inc->user->first_name.' '.$inc->user->last_name),
                'designation'     => $inc->profile?->getDesignation?->name,
                'last_increment'  => $inc->last_increment_date?->format('d/m/Y'),
                'next_increment'  => $inc->next_increment_date->format('d/m/Y'),
                'status'          => $status,
            ];
        };
        $response = [];

        foreach (['upcoming', 'pending'] as $key) {
            if ($bucket !== 'all' && $bucket !== $key) {
                continue;
            }

            $response[$key] = $buckets[$key]
                ->orderBy('next_increment_date')
                ->get()
                ->map(fn ($inc) => $makeCard($inc, $key));
        }

        return $this->successResponse($response);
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
