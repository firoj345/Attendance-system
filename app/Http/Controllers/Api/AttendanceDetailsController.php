<?php

namespace App\Http\Controllers\Api;

use DateTime;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Leave;
use Carbon\CarbonPeriod;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\ManageShift;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Traits\AttendanceHelper;
use Illuminate\Support\Str;
use App\Exports\AttendanceExport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use App\Models\AttendanceHoursSummary;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Http\Controllers\Api\DashboardController;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceDetailsController extends Controller
{
    use AttendanceHelper;

    public function workingHoursSummary(Request $request)
    {
        try {
            $user = Auth::user();
            $tenantId = $user->tenant_id;

            $search = trim(preg_replace('/\s+/', ' ', $request->search ?? ''));
            $searchArr = explode(' ', $search);
            $departmentId = $request->input('department_id');
            $filter = $request->input('filter', 'Today');
            $perPage = $request->input('per_page', 10);
            $page = $request->input('page', 1);


            [$startDate, $endDate] = match ($filter) {
                'yesterday' => [Carbon::yesterday()->startOfDay(), Carbon::yesterday()->endOfDay()],
                'last_7_days' => [Carbon::now()->subDays(6)->startOfDay(), Carbon::now()->endOfDay()],
                'this_month' => [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()],
                default => [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()],
            };

            $hasAttendance = Attendance::where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->exists();
            // $isToday = $startDate->isToday() && $endDate->isToday();
            if ($hasAttendance) {
                $request->merge(['id' => $user->id]);
                (new DashboardController)->attendanceHoursSummary($request);
            }
            $config = TenantConfig::where('tenant_id', $tenantId)->first();
            $workingHours = $config->config['hours']['working_hours'] ?? '08:00:00';
            $workingLimit = $this->timeToSeconds($workingHours);

            $usersQuery = User::where('role_id', '!=', 1)
                ->where('tenant_id', $tenantId)
                ->whereHas('profile', function ($q) use ($departmentId) {
                    if ($departmentId && $departmentId !== 'all') {
                        $q->where('department_id', $departmentId);
                    }
                })
                ->when(!empty($search), function ($query) use ($search, $searchArr) {
                    $query->where(function ($q) use ($search, $searchArr) {
                        if (count($searchArr) === 2) {
                            $q->where(function ($subQ) use ($searchArr) {
                                $subQ->where('first_name', 'like', '%' . $searchArr[0] . '%')
                                    ->where('last_name', 'like', '%' . $searchArr[1] . '%');
                            });
                        } else if (count($searchArr) === 1) {
                            $q->where(function ($subQ) use ($searchArr) {
                                $subQ->where('first_name', 'like', '%' . $searchArr[0] . '%')
                                    ->orWhere('last_name', 'like', '%' . $searchArr[0] . '%');
                            });
                        }
                        $q->orWhere('email', 'like', "%$search%");
                    });
                })
                ->with([
                    'profile.getDesignation',
                    'workSummary' => function ($q) use ($startDate, $endDate) {
                        $q->whereBetween('created_at', [$startDate, $endDate])
                            ->select(['user_id', 'working_hours', 'break_hours', 'working_status', 'date']);
                    }
                ]);

            $users = $usersQuery->get()->map(function ($user) use ($workingLimit) {
                $totalWorking = $user->workSummary->sum('working_hours') ?? 0;
                $totalBreak = $user->workSummary->sum('break_hours') ?? 0;
                $status = $user->workSummary->last()->working_status ?? 'Offline';
                $overtimeSecs = max(0, $totalWorking - $workingLimit);

                return [
                    'user_id' => $user->_id,
                    'full_name' => $user->first_name . ' ' . $user->last_name,
                    'photo' => $user->profile->photo ?? "",
                    'designation' => $user->profile->getDesignation->name ?? null,
                    'working_hours' => formatDuration($totalWorking),
                    'break_hours' => formatDuration($totalBreak),
                    'working_status' => $status,
                    'overtime_hours' => formatDuration($overtimeSecs),
                    'working_hours_seconds' => $totalWorking,
                ];
            })->sortByDesc('working_hours_seconds')->values();

            $total = $users->count();
            $offset = ($page - 1) * $perPage;
            $paginatedUsers = $users->slice($offset, $perPage)->values();

            // Build pagination data
            $lastPage = ceil($total / $perPage);
            $from = $total > 0 ? $offset + 1 : null;
            $to = min($offset + $perPage, $total);

            $paginatedResponse = [
                'data' => $paginatedUsers,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                    'from' => $from,
                    'to' => $to,
                    'has_more_pages' => $page < $lastPage,
                ]
            ];

            return $this->successResponse($paginatedResponse, 'Attendance report generated successfully', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to generate report: ' . $e->getMessage(), 500);
        }
    }

    // Convert HH:mm:ss to seconds
    private function timeToSeconds($timeString)
    {
        [$h, $m, $s] = array_pad(explode(':', $timeString), 3, 0);
        return ($h * 3600) + ($m * 60) + $s;
    }

    public function totalMemberStatus(Request $request)
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id;
        $startDate = Carbon::now()->startOfDay();
        $endDate = Carbon::now()->endOfDay();
        $today = Carbon::today()->format('Y-m-d');

        // Get tenant config
        $config = TenantConfig::where('tenant_id', $tenantId)->first();
        $grace = (int)($config->config['thresholds']['details']['grace_period'] ?? 0);
        // Get active users
        $users = User::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with('profile') // eager load profile to avoid N+1
            ->get();
        $todayAttendance = Attendance::whereBetween('created_at', [new DateTime($startDate), new DateTime($endDate)])
            ->where('type', 'in')
            ->where('shift', 'start')
            ->where('message', 'Clocking in')
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $users->pluck('_id'))
            ->select('user_id', 'time')
            ->get()
            ->keyBy('user_id');

        $absentCount = Leave::where('tenant_id', $tenantId)
            ->whereIn('leave_status', [1, 2])
            ->where('details', 'elemMatch', [
                'created_at' => $today,
                'session' => 'FULL DAY'
            ])
            ->count();

        $totalPresentMembers = $todayAttendance->count();
        $lateCount = 0;
        foreach ($users as $usr) {
            if (
                $todayAttendance->has($usr->_id) &&
                $usr->profile &&
                $usr->profile->custom_start_time
            ) {
                $shiftStart = Carbon::createFromFormat(
                    'h:i A',
                    $usr->profile->custom_start_time,
                    config('app.timezone')
                );

                $graceLimit = $shiftStart->copy()->addMinutes($grace);
                $loginTime = Carbon::createFromTimestampUTC(
                    $todayAttendance[$usr->_id]->time
                )->setTimezone(config('app.timezone'));

                if ($loginTime->gt($graceLimit)) {
                    $lateCount++;
                }
            }
        }
        $yesterdayStart = Carbon::yesterday()->startOfDay()->timestamp;
        $yesterdayEnd = Carbon::yesterday()->endOfDay()->timestamp;
        $yesterdayPresent = Attendance::whereBetween('created_at', [$yesterdayStart, $yesterdayEnd])
            ->where('shift', 'start')
            ->where('tenant_id', $tenantId)
            ->where('message', 'Clocking in')
            ->whereIn('user_id', $users->pluck('_id'))
            ->count();
        $percentageChange = $yesterdayPresent == 0
            ? ($totalPresentMembers > 0 ? 100 : 0)
            : round((($totalPresentMembers - $yesterdayPresent) / $yesterdayPresent) * 100, 2);

        return $this->successResponse([
            'date' => $today,
            'totalMembers' => $users->count(),
            'totalPresentMembers' => $totalPresentMembers,
            'totalAbsentMembers' => $absentCount,
            'totalLateMembers' => $lateCount,
            'attendancePercentage' => $percentageChange,
        ], 'Attendance summary', 200);
    }

    public function getMonthlyAttendanceReport(Request $request)
    {
        try {
            $user = Auth::user();
            $tenantId = $user->tenant_id;
            $monthInput = $request->input('month', now()->format('F'));
            $year = $request->input('year', now()->year);
            $departmentName = $request->input('department');

            // Fetch tenant configuration
            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            $weeklyOffs = $tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];
            $dayOfWeekMap = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
            $weeklyOffNumbers = array_map(fn($day) => $dayOfWeekMap[strtolower($day)] ?? null, $weeklyOffs);
            $weeklyOffNumbers = array_filter($weeklyOffNumbers, fn($n) => $n !== null);

            // Determine the start and end dates of the month
            if (is_numeric($monthInput)) {
                $month = (int)$monthInput;
                if ($month < 1 || $month > 12) {
                    return $this->errorResponse('Month must be between 1 and 12', 400);
                }
            } else {
                $parsedDate = Carbon::parse("1 $monthInput $year");
                $month = $parsedDate->month;
            }
            $startDate = Carbon::create($year, $month, 1)->startOfDay();
            $endDate = $startDate->copy()->endOfMonth()->endOfDay();

            // 1. Get filtered users in a single query
            $usersQuery = User::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->where('role_id', '!=', 1);

            if ($departmentName) {
                $department = Department::where('tenant_id', $tenantId)
                    ->where('name', 'like', '%' . $departmentName . '%')
                    ->first();
                if (!$department) {
                    return $this->errorResponse('Department not found', 404);
                }
                $usersQuery->whereHas('profile', fn($query) => $query->where('department_id', $department->_id));
            }

            $users = $usersQuery->get(['_id']);
            $totalUsers = $users->count();

            if ($totalUsers === 0) {
                $message = $departmentName ? "No users found in department: $departmentName" : 'No users found.';
                return $this->successResponse([], $message);
            }

            $userIds = $users->pluck('_id')->toArray();

            // 2. Perform a single database query to get all attendance records for the month
            $attendances = Attendance::where('tenant_id', $tenantId)
                ->whereIn('user_id', $userIds)
                ->whereBetween('date', [$startDate, $endDate])
                ->where('shift', 'start')
                ->where('message', 'Clocking in')
                ->get();

            $attendanceData = [];
            $presentCounts = $attendances->groupBy(fn($item) => $item->date->format('Y-m-d'))->map->count();

            // 3. Iterate through the dates to build the report
            $dailyAttendance = [];
            $currentDay = $startDate->copy();
            while ($currentDay->lte($endDate)) {
                if (!in_array($currentDay->dayOfWeek, $weeklyOffNumbers)) {
                    $dateString = $currentDay->format('Y-m-d');
                    $presentCount = $presentCounts[$dateString] ?? 0;
                    $attendancePercentage = $totalUsers > 0 ? round(($presentCount / $totalUsers) * 100, 2) : 0;

                    $dailyAttendance[] = [
                        'date' => $dateString,
                        'day' => $currentDay->format('l'),
                        'present_count' => $presentCount,
                        'total_users' => $totalUsers,
                        'attendance_percentage' => $attendancePercentage
                    ];
                }
                $currentDay->addDay();
            }

            // 4. Calculate overall statistics
            $totalWorkingDays = count($dailyAttendance);
            $totalActualAttendance = array_sum(array_column($dailyAttendance, 'present_count'));
            $totalPossibleAttendance = $totalUsers * $totalWorkingDays;
            $overallAttendancePercentage = $totalPossibleAttendance > 0 ? round(($totalActualAttendance / $totalPossibleAttendance) * 100, 2) : 0;

            $response = [
                'month' => $startDate->format('F'),
                'year' => $year,
                'department' => $departmentName ?? 'All Departments',
                'total_users' => $totalUsers,
                'total_working_days' => $totalWorkingDays,
                'overall_attendance_percentage' => $overallAttendancePercentage,
                'data' => $dailyAttendance
            ];

            if ($departmentName && isset($department)) {
                $response['department_details'] = ['id' => $department->_id, 'name' => $department->name, 'created_at' => $department->created_at];
            }

            return $this->successResponse($response, 'Monthly attendance report generated');
        } catch (\Exception $e) {
            Log::error('Working hours summary error: ' . $e->getMessage());
            return $this->errorResponse('Failed to generate report: ' . $e->getMessage(), 500);
        }
    }

    public function presentMembersDetails(Request $request)
    {
        $user = Auth::user();
        // $allowedRoles = [1, 2, 3];
        // if (!in_array($user->role_id, $allowedRoles)) {
        //     return $this->errorResponse('Permission denied. Only Super Admins, Admins, or HR can view present members.', 403);
        // }
        $tenantId = $user->tenant_id;
        if (!$tenantId) {
            return $this->errorResponse('Tenant ID not found for the user.', 400);
        }

        $startDate = Carbon::parse($request->input('start_date', now()))->startOfDay();
        $endDate = Carbon::parse($request->input('end_date', now()))->endOfDay();
        $perPage = $request->input('per_page', 10);
        $search = $request->input('search', '');
        $users = User::where('tenant_id', $tenantId)
            ->where('is_active', true)->get();
        $todayAttendance = Attendance::whereBetween('date', [new DateTime($startDate), new DateTime($endDate)])
            ->where('type', 'in')
            ->where('shift', 'start')
            ->where('message', 'Clocking in')
            ->whereIn('user_id', $users->pluck('_id'))
            ->select('user_id', 'time')
            ->get()
            ->keyBy('user_id');
        $yesterdayStart = Carbon::yesterday()->startOfDay()->timestamp;
        $yesterdayEnd = Carbon::yesterday()->endOfDay()->timestamp;
        $yesterdayPresent = Attendance::whereBetween('date', [$yesterdayStart, $yesterdayEnd])
            ->where('shift', 'start')
            ->where('message', 'Clocking in')
            ->whereIn('user_id', $users->pluck('_id'))
            ->count();
        $totalPresentMembers = $todayAttendance->count();
        $percentageChange = $yesterdayPresent == 0
            ? ($totalPresentMembers > 0 ? 100 : 0)
            : round((($totalPresentMembers - $yesterdayPresent) / $yesterdayPresent) * 100, 2);
        // $totalPresentMembers = $todayAttendance->count();
        // Build the query
        $presentMembersQuery = Attendance::query()
            ->where('tenant_id', $tenantId)
            ->whereBetween('date', [$startDate, $endDate])
            ->where('shift', 'start')
            ->where('message', 'Clocking in')
            ->with(['user' => function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId)
                    ->select('_id', 'tenant_id', 'first_name', 'last_name', 'email');
            }, 'user.profile' => function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId)
                    ->select('_id', 'user_id', 'custom_start_time', 'custom_end_time', 'photo');
            }]);
        if ($search) {
            $presentMembersQuery->whereHas('user', function ($query) use ($search, $tenantId) {
                $query->where('tenant_id', $tenantId)
                    ->where(function ($q) use ($search) {
                        $q->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $attendance = $presentMembersQuery->paginate($perPage);

        return $this->successResponse([
            'success' => true,
            'total_present_members' => $attendance->total(),
            'percentage' => $percentageChange,
            'members' => $attendance->map(function ($row) {
                return [
                    'id' => $row->user->_id,
                    'first_name' => $row->user->first_name,
                    'last_name' => $row->user->last_name,
                    'email' => $row->user->email,
                    'profile' => $row->user->profile ? [
                        'custom_start_time' => $row->user->profile->custom_start_time,
                        'custom_end_time' => $row->user->profile->custom_end_time,
                        'photo' => $row->user->profile->photo,
                    ] : null,
                ];
            })->toArray(),
            'pagination' => [
                'current_page' => $attendance->currentPage(),
                'last_page' => $attendance->lastPage(),
                'per_page' => $attendance->perPage(),
                'links' => [
                    'next' => $attendance->nextPageUrl(),
                    'prev' => $attendance->previousPageUrl(),
                ],
            ],
        ], 'Present members list fetched');
    }


    public function absentMembersDetails(Request $request)
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id;
        if (!$tenantId) {
            return $this->errorResponse('Tenant ID not found for the user.', 400);
        }
        $startDate = Carbon::parse($request->input('start_date', today()))->startOfDay()->toDateString();
        $endDate = Carbon::parse($request->input('end_date', today()))->endOfDay()->toDateString();
        $perPage = $request->input('per_page', 10);
        $search = trim($request->input('search', ''));

        $absentQuery = User::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('role_id', '!=', 1)
            ->whereHas('leaves', function ($q) use ($startDate, $endDate, $tenantId) {
                $q->where('tenant_id', $tenantId)
                    ->whereIn('leave_status', [1, 2])
                    ->where('details', 'elemMatch', [
                        'session' => 'FULL DAY'
                    ])
                    ->where('start_date', '<=', $endDate)
                    ->where('end_date', '>=', $startDate);
            });


        if ($search !== '') {
            $pattern = '%' . $search . '%';
            $absentQuery->where(function ($q) use ($pattern) {
                $q->where('first_name', 'like', $pattern)
                    ->orWhere('last_name', 'like', $pattern)
                    ->orWhere('email', 'like', $pattern);
            });
        }
        $absentMembers = $absentQuery
            ->select('_id', 'tenant_id', 'first_name', 'last_name', 'email')
            ->with(['profile' => function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)
                    ->select('_id', 'user_id', 'photo');
            }])
            ->orderBy('first_name')
            ->paginate($perPage);

        return $this->successResponse([
            'success' => true,
            'total_absent_members' => $absentMembers->total(),
            'members' => $absentMembers->map(function ($member) {
                return [
                    'id' => $member->_id,
                    'first_name' => $member->first_name,
                    'last_name' => $member->last_name,
                    'email' => $member->email,
                    'profile' => $member->profile ? [
                        'photo' => $member->profile->photo,
                    ] : null,
                ];
            })->toArray(),
            'pagination' => [
                'current_page' => $absentMembers->currentPage(),
                'last_page' => $absentMembers->lastPage(),
                'per_page' => $absentMembers->perPage(),
                'links' => [
                    'next' => $absentMembers->nextPageUrl(),
                    'prev' => $absentMembers->previousPageUrl(),
                ],
            ],
        ], 'Absent members list fetched');
    }

    public function lateMembersDetails(Request $request)
    {
        // Get the authenticated user
        $user = Auth::user();
        $tenantId = $user->tenant_id;
        $validated = $request->validate([
            'start_date' => 'sometimes|date',
            'end_date' => 'sometimes|date|after_or_equal:start_date',
            'per_page' => 'sometimes|integer|min:1',
            'search' => 'sometimes|string|max:255',
        ]);

        // Parse request parameters
        $startDate = Carbon::parse($request->input('start_date', today()))->startOfDay();
        $endDate = Carbon::parse($request->input('end_date', today()))->endOfDay();
        $perPage = $request->input('per_page', 10);
        $search = trim($request->input('search', ''));

        $config = TenantConfig::where('tenant_id', $tenantId)->first();
        $grace = (int)($config->config['thresholds']['details']['grace_period'] ?? 0);;

        // Build the query
        $query = Attendance::where('tenant_id', $tenantId)
            ->whereBetween('date', [$startDate, $endDate])
            ->where('shift', 'start')
            ->where('type', 'in')
            ->with([
                'user' => function ($q) use ($tenantId) {
                    $q->where('tenant_id', $tenantId)
                        ->select('_id', 'tenant_id', 'first_name', 'last_name', 'email');
                },
                'user.profile' => function ($q) use ($tenantId) {
                    $q->where('tenant_id', $tenantId)
                        ->select('_id', 'user_id', 'custom_start_time', 'custom_end_time', 'photo');
                }
            ]);
        if ($search !== '') {
            $pattern = '%' . $search . '%';
            $query->whereHas('user', function ($q) use ($pattern, $tenantId) {
                $q->where('tenant_id', $tenantId)
                    ->where(function ($q2) use ($pattern) {
                        $q2->where('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                            ->orWhere('email', 'like', $pattern);
                    });
            });
        }
        $attendances = $query->paginate($perPage);
        $lateUsers = $attendances->getCollection()
            ->filter(function ($att) use ($grace) {
                $user = $att->user;
                $profile = optional($user)->profile;
                if (!$user || !$profile || !$profile->custom_start_time) {
                    return false;
                }
                try {
                    $attendanceDate = $att->date->toDateString();
                    $shiftStart = Carbon::createFromFormat(
                        'Y-m-d h:i A',
                        "{$attendanceDate} {$profile->custom_start_time}",
                        config('app.timezone')
                    );

                    if (!$shiftStart) {
                        return false;
                    }

                    $graceLimit = $shiftStart->copy()->addMinutes($grace);

                    $loginTime = Carbon::createFromTimestampUTC($att->time)
                        ->setTimezone(config('app.timezone'));

                    return $loginTime->gt($graceLimit);
                } catch (\Exception $e) {
                    return false;
                }
            })
            ->unique('user._id')
            ->values()
            ->map(function ($att) {
                return [
                    'id' => $att->user->_id,
                    'first_name' => $att->user->first_name,
                    'last_name' => $att->user->last_name,
                    'email' => $att->user->email,
                    'profile' => $att->user->profile ? [
                        'custom_start_time' => $att->user->profile->custom_start_time,
                        'custom_end_time' => $att->user->profile->custom_end_time,
                        'photo' => $att->user->profile->photo,
                    ] : null,
                ];
            });

        return $this->successResponse([
            'success' => true,
            'total_late_members' => $lateUsers->count(),
            'members' => $lateUsers->toArray(),
            'pagination' => [
                'current_page' => $attendances->currentPage(),
                'last_page' => $attendances->lastPage(),
                'per_page' => $attendances->perPage(),
                'links' => [
                    'next' => $attendances->nextPageUrl(),
                    'prev' => $attendances->previousPageUrl(),
                ],
            ],
        ], 'Late Members Details');
    }


    public function attendanceList(Request $request)
    {
        try {
            $user = Auth::user();
            $tenantId = $user->tenant_id;
            $dateInput = $request->input('date');
            $startDate = $dateInput ? Carbon::parse($dateInput)->startOfDay() : Carbon::today()->startOfDay();
            $endDate = $startDate->copy()->endOfDay();
            $searchInput = trim($request->input('search', ''));
            $searchTerms = null;
            if ($searchInput) {
                $search = preg_replace('/\s+/', ' ', $searchInput);
                $searchArr = explode(' ', $search);
                $searchTerms = [
                    'full_search' => $search,
                    'first_name' => $searchArr[0] ?? '',
                    'last_name' => count($searchArr) >= 2 ? implode(' ', array_slice($searchArr, 1)) : ($searchArr[0] ?? '')
                ];
            }
            $departmentId = null;
            if ($request->filled('department_name')) {
                $department = Department::where('name', 'like', "%{$request->department_name}%")
                    ->select('_id')
                    ->first();
                $departmentId = $department->_id;
            }
            $designationName = trim($request->input('designation_name', ''));
            $status = strtolower(trim($request->input('status', '')));
            $perPage = (int) $request->input('per_page', 10);
            $page = (int) $request->input('page', 1);

            // Query with relationships
            $query = User::with([
                'profile.getDesignation:designation_id,name',
                'profile.department:name',
                'profile.getShift',
                'leaveBalance',
                'workSummary' => fn($q) => $q
                    ->whereBetween('created_at', [$startDate, $endDate]),
                'attendances' => fn($q) => $q->whereBetween('crea ted_at', [$startDate, $endDate])

            ])->where('is_active', true)
                ->whereNotIn('role_id', [1, 2])
                ->where('tenant_id', $tenantId)
                ->when($searchTerms, function ($query) use ($searchTerms) {
                    return $query->where(function ($q) use ($searchTerms) {
                        $q->where('first_name', 'like', "%{$searchTerms['first_name']}%")
                            ->orWhere('last_name', 'like', "%{$searchTerms['last_name']}%")
                            ->orWhere('email', 'like', "%{$searchTerms['full_search']}%");
                    });
                });

            if ($departmentId) {
                $query->whereHas('profile', fn($q) => $q->where('department_id', $departmentId));
            }
            if ($designationName) {
                $query->whereHas('profile.getDesignation', fn($q) => $q->where('name', 'like', "%{$designationName}%"));
            }
            if ($status) {
                $query->whereHas('workSummary', function ($q) use ($status) {
                    $regex = new \MongoDB\BSON\Regex('^' . preg_quote(strtolower($status), '/') . '$', 'i');
                    $q->whereRaw(['working_status' => $regex]);
                });
            }

            $employees = $query->get();
            $items = $employees->map(function ($employee) use ($status, $startDate, $endDate) {
                $summary = $employee->workSummary->first() ?? collect([
                    'session_hours' => 0,
                    'working_hours' => 0,
                    'break_hours' => 0,
                    'rest_room_hours' => 0,
                    'working_status' => 'Offline'
                ]);

                $leaveBalance = optional($employee->leaveBalance->first())->balanced_leaves ?? [1 => 0, 2 => 0];
                $cl = $leaveBalance[1] ?? 0;
                $sl = $leaveBalance[2] ?? 0;

                $clockIn = optional($employee->attendances
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->where('shift', 'start')
                    ->sortBy('created_at')
                    ->first())->created_at;

                $clockOut = optional($employee->attendances
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->where('shift', 'over')
                    ->sortByDesc('created_at')
                    ->first())->created_at;

                $item = [
                    'first_name' => $employee->first_name,
                    'last_name' => $employee->last_name,
                    'department' => $employee->profile->department->name ?? 'N/A',
                    'work_time' => formatDuration($summary['working_hours']),
                    'break_time' => formatDuration($summary['break_hours']),
                    'rest_room_time' => formatDuration($summary['rest_room_hours']),
                    'clock_in_time' => $clockIn ? Carbon::parse($clockIn)->setTimezone('Asia/Kolkata')->format('h:i A') : '00:00',
                    'clock_out_time' => $clockOut ? Carbon::parse($clockOut)->setTimezone('Asia/Kolkata')->format('h:i A') : '00:00',
                    'status' => $summary['working_status'],
                    'leave_balance' => "CL {$cl} - SL {$sl}",
                    'designation' => $employee->profile->getDesignation->name ?? 'N/A',
                    'photo' => $employee->profile->photo ?? '',
                    'working_hours_seconds' => $summary['working_hours'],
                ];
                return $item;
            })->filter()
                ->sortByDesc('working_hours_seconds')
                ->values();
            $total = count($items);
            $lastPage = ceil($total / $perPage);
            $offset = ($page - 1) * $perPage;
            $paginatedData = $items->slice($offset, $perPage)->values()->map(function ($item) {
                unset($item['working_hours_seconds']);
                return $item;
            });
            $from = $total > 0 ? $offset + 1 : null;
            $to = min($offset + $perPage, $total);
            $pagination = [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $from,
                'to' => $to,
                'has_more_pages' => $page < $lastPage,
            ];
            return $this->successResponse([
                'attendance' => $paginatedData,
                'pagination' => $pagination
            ], 'Attendance list fetched successfully');
        } catch (\Exception $e) {
            return $this->errorResponse('Failed to fetch attendance list: ' . $e->getMessage(), 500);
        }
    }


    public function attendanceDetails(Request $request)
    {
        $user = Auth::user();
        $userId = $request->id ?? '';
        if ($userId == '') {
            return $this->errorResponse('User ID is required', 400);
        }
        $tenantId = $user->tenant_id ?? null;
        // Handle date ranges
        $startDate = Carbon::now()->startOfWeek()->setTime(8, 0)->format('Y-m-d H:i:s');
        $endDate   = Carbon::now()->endOfWeek()->setTime(8, 0)->format('Y-m-d H:i:s');
        $call_func = false;
        if ($request->has('date') && $request->date) {
            $dateRange = explode("to", $request->date);
            $startDate = trim($dateRange[0]);
            $endDate   = isset($dateRange[1]) ? trim($dateRange[1]) : $startDate;
            $endDate  .= " 08:00:00";
            $curr_day = Carbon::today()->setTime(8, 0)->format('d-m-Y H:i:s');
            $prev_day = Carbon::yesterday()->setTime(8, 0)->format('d-m-Y H:i:s');
            $arr_days = [$curr_day, $prev_day];
            if (in_array($startDate, $arr_days) || in_array($endDate, $arr_days)) {
                $call_func = true;
            }
        }
        if (!$request->has('date') || $call_func == true) {
            $dashboardController = new DashboardController();
            $request->merge(['id' => $userId]);
            $dashboardController->attendanceHoursSummary($request);
        }

        $user = User::with(['profile' => function ($query) {
            $query->select('_id', 'tenant_id', 'dob', 'user_id', 'photo', 'designation');
        }])
            ->where('_id', $userId)
            ->where('tenant_id', $tenantId)
            ->first(['_id', 'first_name', 'last_name', 'tenant_id']);

        $allAttendance = AttendanceHoursSummary::where("user_id", $userId)
            ->where("tenant_id", $tenantId)
            ->whereBetween("created_at", [new DateTime($startDate), new DateTime($endDate)])
            ->get();

        $tSHours = $tWHours = $tBHours = $tRHours = 0;
        $detailedAttendances = collect();

        $period = CarbonPeriod::create($startDate, $endDate);

        foreach ($period as $date) {
            $currentDate = $date->copy()->setTime(8, 0);
            $totalHours   = $allAttendance->whereBetween('date', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->sum("working_hours");
            $breakHours   = $allAttendance->whereBetween('date', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->sum("break_hours");
            $sessionHours = $allAttendance->whereBetween('date', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->sum("session_hours");
            $restRoomHours = $allAttendance->whereBetween('date', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->sum("rest_room_hours");

            // Call per-user attendance detail (already tenant aware)
            $attendanceDetails = $this->OneUserAttendanceDetails(
                $userId,
                $date->format('Y-m-d'),
                $date->format('Y-m-d')
            );

            $data = [
                "date"             => $date->format("d/m"),
                "work_time"        => $this->secondsToTime($totalHours),
                "break_time"       => $this->secondsToTime($breakHours),
                "session_time"     => $this->secondsToTime($sessionHours),
                "rest_room_time"   => $this->secondsToTime($restRoomHours),
                "attendance_details" => $attendanceDetails,
                "date_wise_shifts" => $this->getShiftType($user->_id, $date->format('d-m-Y'))
            ];

            $detailedAttendances->push($data);

            $tSHours += $sessionHours;
            $tWHours += $totalHours;
            $tBHours += $breakHours;
            $tRHours += $restRoomHours;
        }

        $data = [
            "work_time"      => $this->secondsToTime($tWHours),
            "break_time"     => $this->secondsToTime($tBHours),
            "session_time"   => $this->secondsToTime($tSHours),
            "rest_room_time" => $this->secondsToTime($tRHours),
            "range"          => Carbon::parse($startDate)->format("F d,Y") . " - " . Carbon::parse($endDate)->format("F d,Y")
        ];


        return $this->successResponse([
            'user' => $user,
            'data'       => $data,
            'attendance' => $detailedAttendances
        ], 200);
    }


    public function userAttendanceDetails(Request $request)
    {

        $user = $request->user();
        $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
        $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');

        $current_date = Carbon::now()->format('d-m-Y');
        $currentDateTime = Carbon::now();
        $currentDateTime_timestamp = $currentDateTime->timestamp;
        $autologout_time = '08:01:00';
        $current_date_max_timestamp = strtotime(Carbon::now()->format('d-m-Y') . ' ' . $autologout_time);
        $progress_bar =  $request->progress_bar ?? 0;

        if ($request->has('date')) {
            $date = explode("to", $request->date);
            $startDate = $date[0];
            $endDate = Carbon::parse($date[1] ?? $date[0])->endOfDay();
        }

        if ($progress_bar == 1) {
            $startDate = Carbon::parse($startDate)->format('d-m-Y');
            if ($current_date == $startDate) {

                if ($current_date_max_timestamp > $currentDateTime_timestamp) {
                    $date = Carbon::parse($startDate)->subDay();
                    $startDate = $endDate = $date->format('d-m-Y');
                }
            }
        }

        $detailedAttendances = new Collection;
        $allAttendance = AttendanceHoursSummary::where("user_id", $user->id)->where('tenant_id', $user->tenant_id)->where('date', '>=', new DateTime($startDate))->where('date', '<=', new DateTime($endDate))->get();
        $allAttendanceDetails = Attendance::where("user_id", $user->id)->where('tenant_id', $user->tenant_id)->where('date', '>=', new DateTime($startDate))->where('date', '<=', new DateTime($endDate))->get();

        $period = CarbonPeriod::create($startDate, $endDate);
        $groupedAttendance = $allAttendance->groupBy(function ($item) {
            return Carbon::parse($item->date)->format('Y-m-d');
        });

        foreach ($period as $date1) {

            $date = $date1;
            $dateFormatted = $date->format('Y-m-d');

            $dailyAttendance = $groupedAttendance[$dateFormatted] ?? collect();
            $totalHours = $dailyAttendance->sum("working_hours");
            $breakHours = $dailyAttendance->sum("break_hours");
            $sessionHours = $dailyAttendance->sum("session_hours");
            $restRoomHours = $dailyAttendance->sum("rest_room_hours");
            $attendances = $allAttendanceDetails->filter(function ($item) use ($dateFormatted) {
                return Carbon::parse($item->date)->format('Y-m-d') === $dateFormatted;
            });

            $attendance_details = $this->OneUserAttendanceDetails($user->id, $date->format('d-m-Y'), $date->format('d-m-Y'));
            $count = count($attendances);
            $key = 0;
            $login = null;
            $logout = null;
            foreach ($attendances as $attendance) {
                if ($attendance->type == 'in') {
                    if ($login == null) {
                        $login = date("h:i A", $attendance->time);
                    }
                }
                if ($attendance->type == 'out') {
                    if ($attendance->message == 'Clocking out'  && $key == ($count - 1)) {
                        $logout = date("h:i A", $attendance->time);
                    }
                }

                $attendance->time = date("h:i A", $attendance->time);

                $key++;
            }

            $attendance_details_each = [];
            if (isset($attendance_details['attendance'])) {
                if (count($attendance_details['attendance']) > 0) {
                    $attendance_details_each = $attendance_details['attendance'][0]['sessions'] ?? [];
                }
            }

            $data = [
                "day" => $date->format("l"),
                "date" => $date->format("d/m/Y"),
                "work_time" => $this->secondsToTime($totalHours),
                "break_time" => $this->secondsToTime($breakHours),
                "session_time" => $this->secondsToTime($sessionHours),
                "rest_room_time" => $this->secondsToTime($restRoomHours),
                "sessions" => $attendance_details_each,
                "login" => $login,
                "logout" => $logout,
                "count" => $count,
            ];
            $detailedAttendances->push($data);
        }

        return $this->successResponse([
            'user' => $user,
            'attendance' => $detailedAttendances,
            'startOfWeek' => Carbon::now()->startOfWeek()->format("d-m-Y"),
            'endOfWeek' => Carbon::now()->endOfWeek()->format("d-m-Y"),
        ], "User attendance Details Fetched successfully", 200);
    }




    public function getShiftType($user_id, $date)
    {
        $user_shifts  =  ManageShift::where('user_id', $user_id)->where('shift_date', $date)->first();
        return [
            'time_slot_start' => isset($user_shifts->custom_shift_start) && $user_shifts->custom_shift_start != '' ? $user_shifts->custom_shift_start : '',
            'time_slot_end' => isset($user_shifts->custom_shift_end) && $user_shifts->custom_shift_end != '' ? $user_shifts->custom_shift_end : '',
            'shift_type' => isset($user_shifts->shift_type) && $user_shifts->shift_type != '' ? $user_shifts->shift_type : ''
        ];
    }

    public function updateMeetingStatus(Request $request)
    {

        $user = $request->user();
        $status = $request->input('status');
        if ($status === "in_meeting") {
            $user->update(['in_meeting' => 1]);
            $request->merge(['id' => $user->id]);
            (new DashboardController)->attendanceHoursSummary($request);
            return $this->successResponse([], 'Status updated to In Meeting', 200);
        } else {
            $user->update(['in_meeting' => 0]);
            $request->merge(['id' => $user->id]);
            (new DashboardController)->attendanceHoursSummary($request);
            return $this->successResponse([], 'Status updated to Online', 200);
        }
    }


    public function exportAttendanceCSVorXLS(Request $request)
    {
        $authTenantId = Auth::user()->tenant_id;
        $requestedUserId = $request->user_id ?? null;

        if ($requestedUserId) {
            $requestedUser = User::find($requestedUserId);

            if (!$requestedUser) {
                return response()->json(['error' => 'Requested user not found'], 404);
            }

            if ($requestedUser->tenant_id !== $authTenantId) {
                return response()->json(['error' => 'Unauthorized tenant access'], 403);
            }

            $tenantId = $requestedUser->tenant_id;
        } else {
            $tenantId = $authTenantId; // fallback to auth user tenant
        }
        $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
        $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');
        // $user= Auth::user();
        // $tenantId = $user->tenant_id;

        $search = $request->search ?? '';
        $filterShiftType = $request->filterShiftType ?? '';

        if ($request->has('date')) {
            $date = explode("to", $request->date);
            $startDate = trim($date[0]);
            $endDate = isset($date[1]) ? trim($date[1]) : trim($date[0]);
        }

        // filters
        $status = [1, 2, 3, 4, 5, 6];

        if ($request->filterExportedHeadersType) {
            $status = array_map('intval', json_decode($request->filterExportedHeadersType));
            sort($status);
            $value = 0;
            if (in_array($value, $status)) {
                $status = [1, 2, 3, 4, 5, 6];
            }
        }

        $replacement = [
            1 => 'Login Time',
            2 => 'Logout Time',
            3 => 'Session Time',
            4 => 'Work Time',
            5 => 'Break Time',
            6 => 'IsOnLeave',
        ];

        $variable_headers_list = array_map(function ($v) use ($replacement) {
            return isset($replacement[$v]) ? $replacement[$v] : $v;
        }, $status);

        $user_id     = $request->user_id ?? '';
        $export_type = $request->export_type ?? 'single'; // all,single
        $file_type   = strtolower($request->file_type) == 'csv' ? '.csv' : '.xlsx';

        $over_view_name = 'report_' . date('Y_m_d_H_i_s') . $file_type;
        $over_view_path = 'excel/' . Auth::user()->_id . '/' . $over_view_name;

        //============= CHECK IF ALREADY GENERATED CSV OR NOT FOR LOGGED IN USER ============//
        $file_exist_path = storage_path() . '/app/' . 'public/excel/' . Auth::user()->_id . '/' . $over_view_name;
        if (file_exists($file_exist_path)) {
            unlink($file_exist_path); // delete if already exists
        }

        // get headers
        $return_header_array = $this->headerListForCSV_XLS_export(
            $startDate,
            $endDate,
            $variable_headers_list,
            $tenantId
        );

        $col_array             = $return_header_array['col_array'];
        $variable_col_name_arr = $return_header_array['variable_col'];
        $fixed_col_length      = $return_header_array['fixed_col_length'];
        $variable_col_length   = $return_header_array['variable_col_length'];
        $col_array_length      = $return_header_array['col_array_length'];
        $arr_pos_weekend_holiday = $return_header_array['arr_pos_weekend_holiday'];

        $response_arr = $this->resultDataWithColorMarkedForCSV_XLS_export(
            $startDate,
            $endDate,
            $user_id,
            $col_array,
            $fixed_col_length,
            $variable_col_length,
            $variable_col_name_arr,
            $arr_pos_weekend_holiday,
            $search,
            $filterShiftType,
            $authTenantId
        );

        $result                         = $response_arr['result'] ?? [];
        $mark_work_time_row_array       = $response_arr['mark_work_time_row_array'] ?? [];
        $mark_work_time_col_array       = $response_arr['mark_work_time_col_array'] ?? [];
        $mark_late_row_array            = $response_arr['mark_late_row_array'] ?? [];
        $mark_late_col_array            = $response_arr['mark_late_col_array'] ?? [];
        $mark_weekoff_holiday_row_array = $response_arr['mark_weekoff_holiday_row_array'] ?? [];
        $mark_weekoff_holiday_col_array = $response_arr['mark_weekoff_holiday_col_array'] ?? [];

        // fetch dynamic header cells array and marked color array
        $color_in_xls_status = true;

        if ($color_in_xls_status) {
            $result_cell_arr = $this->getCellRangeAndMarkedColor(
                $col_array,
                $variable_col_name_arr,
                $fixed_col_length,
                $arr_pos_weekend_holiday,
                $mark_work_time_row_array,
                $mark_late_row_array,
                $mark_late_col_array,
                $mark_work_time_col_array,
                $variable_col_length,
                $mark_weekoff_holiday_row_array,
                $mark_weekoff_holiday_col_array
            );

            $cellRangeArr        = $result_cell_arr['cellRangeArr'] ?? [];
            $markRedCellRangeArr = $result_cell_arr['markRedCellRangeArr'] ?? [];
        } else {
            $cellRangeArr        = [];
            $markRedCellRangeArr = [];
        }

        //================= STORE CSV/XLS FILE ================//
        Excel::download(
            new AttendanceExport(
                $col_array,
                $fixed_col_length,
                $variable_col_length,
                $variable_col_name_arr,
                $mark_work_time_row_array,
                $mark_work_time_col_array,
                $mark_late_row_array,
                $mark_late_col_array,
                $arr_pos_weekend_holiday,
                $cellRangeArr,
                $markRedCellRangeArr,
                $result,
                $color_in_xls_status
            ),
            $over_view_name // This MUST end in .xlsx or .csv

        );


        $download_link = asset('storage/excel/' . Auth::user()->_id . '/' . $over_view_name);
        // $physical_path = storage_path('app/public/' . $over_view_path);
        // $public_path = public_path('storage/' . $over_view_path);

        // Log::info('Excel file debug:', [
        //     'over_view_path' => $over_view_path,
        //     'physical_path' => $physical_path,
        //     'public_path' => $public_path,
        //     'physical_exists' => file_exists($physical_path),
        //     'public_exists' => file_exists($public_path),
        //     'symlink_exists' => is_link(public_path('storage')),
        //     'symlink_target' => is_link(public_path('storage')) ? readlink(public_path('storage')) : 'No symlink'
        // ]);
        return $this->successResponse([
            'download_link' => $download_link,
        ]);
    }

    public function exportAttendanceCsv(Request $request)
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id;

        $dateInput = $request->input('date');
        $startDate = $dateInput ? Carbon::parse($dateInput)->startOfDay() : Carbon::today()->startOfDay();
        $endDate = $startDate->copy()->endOfDay();

        $searchInput = trim($request->input('search', ''));
        $searchTerms = null;
        if ($searchInput) {
            $search = preg_replace('/\s+/', ' ', $searchInput);
            $searchArr = explode(' ', $search);
            $searchTerms = [
                'full_search' => $search,
                'first_name' => $searchArr[0] ?? '',
                'last_name' => count($searchArr) >= 2 ? implode(' ', array_slice($searchArr, 1)) : ($searchArr[0] ?? '')
            ];
        }

        $departmentId = null;
        if ($request->filled('department_name')) {
            $department = Department::where('name', 'like', "%{$request->department_name}%")
                ->select('_id')
                ->first();
            if (!$department) {
                return response()->json(['message' => 'Department not found'], 404);
            }
            $departmentId = $department->_id;
        }

        $designationName = trim($request->input('designation_name', ''));
        $status = strtolower(trim($request->input('status', '')));

        $query = User::with([
            'profile.getDesignation:designation_id,name',
            'profile.department:name',
            'profile.getShift',
            'leaveBalance',
            'workSummary' => fn($q) => $q->whereBetween('created_at', [$startDate, $endDate]),
            'attendances' => fn($q) => $q->whereBetween('created_at', [$startDate, $endDate]),
            'leaves' => fn($q) => $q->whereBetween('created_at', [$startDate, $endDate]),
        ])
            ->where('is_active', true)
            ->where('role_id', '!=', 1)
            ->where('tenant_id', $tenantId)
            ->when($searchTerms, function ($query) use ($searchTerms) {
                return $query->where(function ($q) use ($searchTerms) {
                    $q->where('first_name', 'like', "%{$searchTerms['first_name']}%")
                        ->orWhere('last_name', 'like', "%{$searchTerms['last_name']}%")
                        ->orWhere('email', 'like', "%{$searchTerms['full_search']}%");
                });
            });

        if ($departmentId) {
            $query->whereHas('profile', fn($q) => $q->where('department_id', $departmentId));
        }

        if ($designationName) {
            $query->whereHas('profile.getDesignation', fn($q) => $q->where('name', 'like', "%{$designationName}%"));
        }

        $employees = $query->get();

        // Preload reporter names
        $reporterIds = $employees->pluck('profile.reporter')->flatten()->filter()->unique();
        $reporters = User::whereIn('_id', $reporterIds)->get()->keyBy('_id');

        $rows = $employees->map(function ($employee) use ($status, $startDate, $endDate, $reporters) {
            $summary = $employee->workSummary->first() ?? collect([
                'session_hours' => 0,
                'working_hours' => 0,
                'break_hours' => 0,
                'rest_room_hours' => 0,
                'working_status' => 'Offline'
            ]);
            $leaveBalance = optional($employee->leaveBalance->first())->balanced_leaves ?? [1 => 0, 2 => 0];
            $cl = $leaveBalance[1] ?? 0;
            $sl = $leaveBalance[2] ?? 0;

            $clockIn = optional($employee->attendances
                ->where('shift', 'start')
                ->sortBy('created_at')
                ->first())->created_at;

            $clockOut = optional($employee->attendances
                ->where('shift', 'over')
                ->sortByDesc('created_at')
                ->first())->created_at;

            $reporterName = 'N/A';
            if (!empty($employee->profile->reporter)) {
                $reporterId = $employee->profile->reporter[0];
                $reporter = $reporters->get($reporterId);
                if ($reporter) {
                    $reporterName = $reporter->first_name . ' ' . $reporter->last_name;
                }
            }

            $appliedLeavesCount = $employee->leaves->count();
            $approvedLeavesCount = $employee->leaves->where('leave_status', 2)->count();
            $takenLeavesCount = $employee->leaves->where('leave_status', 2)->count();

            $item = [
                'Emp Id' => $employee->profile->emp_id ?? 'N/A',
                'First Name' => $employee->first_name,
                'Last Name' => $employee->last_name,
                'Designation' => $employee->profile->getDesignation->name ?? 'N/A',
                'Shift_Type' => $employee->profile->shift_type ?? 'N/A',
                'Shift Time' => ($employee->profile->custom_start_time ?? '') . ' - ' . ($employee->profile->custom_end_time ?? ''),
                'Reporter' => $reporterName,
                'Applied Leaves' => $appliedLeavesCount ?? 0,
                'Approved Leaves' =>  $approvedLeavesCount ?? 0,
                'Taken Leaves' => $takenLeavesCount ?? 0,
                'Total Session Time' => formatDuration($summary['session_hours']),
                'Total Work Time' => formatDuration($summary['working_hours']),
                'Total Break Time' => formatDuration($summary['break_hours']),
                'Login Time' => $clockIn ? Carbon::parse($clockIn)->format('h:i A') : '00:00',
                'Logout Time' => $clockOut ? Carbon::parse($clockOut)->format('h:i A') : '00:00',
                'Session TimeWork Time' => formatDuration($summary['working_hours']),
            ];

            if ($status && strtolower($item['Session TimeWork Time']) !== strtolower($status)) {
                return null;
            }

            return $item;
        })->filter()->values(); // reset keys

        return $this->successResponse($rows);
    }
}
