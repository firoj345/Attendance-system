<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;



class EventController extends Controller
{

    /**
     * @OA\Get(
     *     path="/api/upcoming-events",
     *     tags={"Events"},
     *     summary="Get all the events",
     *     description="Get the list of upcoming events including birthdays and work anniversaries",
     *     @OA\Parameter(
     *         name="filter",
     *         in="query",
     *         required=false,
     *         description="Filter events by time period",
     *         @OA\Schema(type="string", enum={"this_week", "last_week"}, default="this_week")
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         required=false,
     *         description="Page number",
     *         @OA\Schema(type="integer", default=1)
     *     ),
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         required=false,
     *         description="Items per page",
     *         @OA\Schema(type="integer", default=10)
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Events retrieved successfully",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Events retrieved successfully"),
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(
     *                     property="events",
     *                     type="array",
     *                     @OA\Items(
     *                         type="object",
     *                         @OA\Property(property="id", type="string"),
     *                         @OA\Property(property="employee_name", type="string"),
     *                         @OA\Property(property="email", type="string"),
     *                         @OA\Property(property="event_type", type="string"),
     *                         @OA\Property(property="event_date", type="string"),
     *                         @OA\Property(property="designation", type="string"),
     *                         @OA\Property(property="is_today", type="boolean")
     *                     )
     *                 ),
     *                 @OA\Property(
     *                     property="pagination",
     *                     type="object",
     *                     @OA\Property(property="current_page", type="integer"),
     *                     @OA\Property(property="total", type="integer")
     *                 )
     *             )
     *         )
     *     )
     * )
     */



    public function getUpcomingEvents(Request $request)
    {
        // return;
        $events = new Collection;
        $now = Carbon::today();
        $user = Auth::user();
        $filter = $request->get('filter', 'this_week');

        switch ($filter) {
            case 'this_week':
                $startDate = Carbon::now()->startOfWeek();
                $endDate = Carbon::now()->endOfWeek();
                break;
            case 'last_week':
                $startDate = Carbon::now()->subWeek()->startOfWeek();
                $endDate = Carbon::now()->subWeek()->endOfWeek();
                break;
            case 'this_month':
                $startDate = Carbon::now()->startOfMonth();
                $endDate = Carbon::now()->endOfMonth();
                break;
            case 'last_month':
                $startDate = Carbon::now()->subMonth()->startOfMonth();
                $endDate = Carbon::now()->subMonth()->endOfMonth();
                break;
            default:
                $startDate = Carbon::now()->startOfWeek();
                $endDate = Carbon::now()->endOfWeek();
                break;
        }

        // Get all active employees with their profiles
        $employees = User::where('tenant_id', $user->tenant_id)->with([
            'profile.getDesignation:designation_id,name',
            'profile' => function ($query) {
                $query->select(['_id', 'joining_date', 'dob', 'user_id', 'photo', 'designation']);
            }
        ])
            ->where('is_active', true)
            ->select(['_id', 'first_name', 'last_name', 'email'])
            ->get();

        // Process Work Anniversaries
        $anniversaries = $this->getWorkAnniversaries($employees, $startDate, $endDate);
        $birthdays = $this->getBirthdays($employees, $startDate, $endDate);

        $events = $anniversaries->merge($birthdays);
        $events = $events->sortBy('event_date')->values();

        // Pagination
        $page = $request->get('page', 1);
        $perPage = $request->get('per_page', 10);
        $offset = ($page - 1) * $perPage;

        $paginatedEvents = $events->slice($offset, $perPage)->values();
        $total = $events->count();

        return response()->json([
            'success' => true,
            'message' => 'Events retrieved successfully',
            'data' => [
                'events' => $paginatedEvents,
                'event_filters' => ['this_week', 'last_week', 'this_month', 'last_month'],
                'pagination' => [
                    'current_page' => (int)$page,
                    'per_page' => (int)$perPage,
                    'total' => $total,
                    'last_page' => ceil($total / $perPage),
                    'from' => $offset + 1,
                    'to' => min($offset + $perPage, $total)
                ],
                // 'summary' => [
                //     'total_events' => $total,
                //     'work_anniversaries' => $anniversaries->count(),
                //     'birthdays' => $birthdays->count()
                // ]
            ]
        ]);
    }

    private function getWorkAnniversaries($employees, $startDate, $endDate)
    {
        $anniversaries = new Collection;
        $currentYear = Carbon::now()->year;

        foreach ($employees as $employee) {
            if (@$employee->profile->joining_date) {
                try {
                    $joiningDate = Carbon::parse($employee->profile->joining_date);
                    $anniversaryDate = $joiningDate->copy()->year($currentYear);
                    if ($anniversaryDate->lt(Carbon::now()->startOfDay())) {
                        $anniversaryDate = $joiningDate->copy()->year($currentYear + 1);
                    }

                    if ($anniversaryDate->between($startDate, $endDate)) {
                        $years = $currentYear - $joiningDate->year;
                        if ($years > 0) {
                            $anniversaries->push([
                                'id' => $employee->_id,
                                'first_name' => $employee->first_name,
                                'last_name' => $employee->last_name,
                                'email' => $employee->email,
                                'event_type' => 'work_anniversary',
                                'event_color' => '#CC00FF',
                                'event_date_formatted' => $anniversaryDate->format('j M Y'),
                                'years_completed' => $this->formatOrdinal($years),
                            ]);
                        }
                    }
                } catch (\Exception $e) {
                    // Handle exception silently
                }
            }
        }

        return $anniversaries;
    }

    private function getBirthdays($employees, $startDate, $endDate)
    {
        $birthdays = new Collection;
        $currentYear = Carbon::now()->year;

        foreach ($employees as $employee) {
            if (@$employee->profile->dob) {
                try {
                    $birthDate = Carbon::parse($employee->profile->dob);
                    $birthdayThisYear = Carbon::create($currentYear, $birthDate->month, $birthDate->day);

                    // If birthday has passed this year, check next year
                    if ($birthdayThisYear->lt(Carbon::now()->startOfDay())) {
                        $birthdayThisYear = Carbon::create($currentYear + 1, $birthDate->month, $birthDate->day);
                    }

                    if ($birthdayThisYear->between($startDate, $endDate)) {
                        $age = $birthdayThisYear->year - $birthDate->year;

                        $birthdays->push([
                            'id' => $employee->_id,
                            'first_name' => $employee->first_name,
                            'last_name' => $employee->last_name,
                            'email' => $employee->email,
                            'event_type' => 'birthday',
                            'event_color' => '#FF6A00',
                            'event_date_formatted' => $birthdayThisYear->format('j M Y'),
                            'birth_date' => $birthDate->format('Y-m-d'),
                        ]);
                    }
                } catch (\Exception $e) {
                    // Handle exception silently
                }
            }
        }

        return $birthdays;
    }

    // Keep your existing methods for backward compatibility
    public function upcomingWorkAnniversaries(Request $request)
    {
        // Redirect to new unified endpoint
        return $this->getUpcomingEvents($request->merge(['filter' => 'this_week']));
    }

    public function upcomingBirthdayEvents(Request $request)
    {
        // Redirect to new unified endpoint  
        return $this->getUpcomingEvents($request->merge(['filter' => 'this_week']));
    }

    private function formatOrdinal($number)
    {
        $suffix = match ($number % 100) {
            11, 12, 13 => 'th',
            default => match ($number % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th'
            }
        };

        return $number . $suffix;
    }
}
