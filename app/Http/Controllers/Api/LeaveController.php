<?php

namespace App\Http\Controllers\Api;

use DateTime;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Leave;
use App\Models\Tenant;
use App\Models\Holiday;
use App\Models\Settings;
use Carbon\CarbonPeriod;
use App\Models\LeaveType;
use App\Models\Attendance;
use App\Models\Department;
use App\Traits\LeaveHelper;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\BalancedLeaves;
use App\Traits\AttendanceHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

class LeaveController extends Controller
{

    use LeaveHelper;
    use AttendanceHelper;



    public function index(Request $request)
    {
        $user = $request->user();
         if(!$user->hasPermission('view_leave_requests')) {
                return $this->errorResponse('Unauthorized: You do not have permission to view leave requests.', 403);
            }
        $per_page = $request->per_page ?? 10;
        $search = trim(preg_replace('/\s+/', ' ', $request->search ?? ''));
        $status = [1, 2, 4];
        if ($request->filled('filterLeave')) {
            $status = array_map('intval', json_decode($request->filterLeave));
            if (in_array(0, $status)) {
                $status = [1, 2, 4];
            }
        }
        try {
            $query = Leave::with([
                'user:_id,first_name,last_name,email,department_id',
                'user.profile:user_id,photo,department_id,designation',
                'user.profile.department:_id,name',
                'user.profile.getDesignation:designation_id,name',
            ])->where('tenant_id', $user->tenant_id)->whereIn('leave_status', $status);

            if ($user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                $userIds = getUserIdsByReporter($user->_id);
                $query->whereIn('user_id', $userIds)->orWhere('user_id', $user->id);
            }
            if (!$user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                $query->where('user_id', $user->id);
            }



            // Apply user filters (name search and department)
            if (!empty($search) || ($request->filled('department') && $request->department !== 'all')) {
                $userQuery = User::where('tenant_id', $user->tenant_id);

                if (!empty($search)) {
                    $userQuery->where(function ($q) use ($search) {
                        $searchWords = explode(' ', $search);
                        foreach ($searchWords as $word) {
                            $pattern = new \MongoDB\BSON\Regex(preg_quote($word), 'i');
                            $q->where(function ($subQ) use ($pattern) {
                                $subQ->where('first_name', 'regex', $pattern)
                                    ->orWhere('last_name', 'regex', $pattern);
                            });
                        }
                    });
                }
                if ($request->filled('department') && $request->department !== 'all') {
                    $userQuery->whereHas('profile', function ($q) use ($request) {
                        $q->where('department_id', $request->department);
                    });
                }
                $userIds = $userQuery->pluck('id')->toArray();
                if (!empty($userIds)) {
                    $query->whereIn('user_id', $userIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
            if ($request->filled('leave_type')) {
                $query->where('details.type', $request->leave_type);
            }
            if ($request->filled('date')) {
                $dates = explode('to', $request->date);
                $startDate = Carbon::parse(trim($dates[0]))->startOfDay()->toDateString();
                $endDate = isset($dates[1]) ? Carbon::parse(trim($dates[1]))->endOfDay()->toDateString() : $startDate;
                $query->where('detail.date', '>=', $startDate)
                    ->where('details.date', '<=', $endDate);
            }
            $leaves = $query->latest()->paginate($per_page);
            $allApprovedByIds = collect($leaves->items())
                ->pluck('approved_by')
                ->flatten()
                ->unique()
                ->filter()
                ->toArray();

            $approvedUsers = User::whereIn('_id', $allApprovedByIds)
                ->with([
                    'role' => function ($q) {
                        $q->select('role_id', 'name');
                    }
                ])
                ->select('_id', 'first_name', 'last_name', 'email', 'role_id')
                ->get()
                ->keyBy('_id');

            $leaves->getCollection()->transform(function ($leave) use ($approvedUsers) {
                $user = $leave->user;
                $profile = $user?->profile;
                $approvedByUsers = collect($leave->approved_by)->map(function ($id) use ($approvedUsers) {
                    $approvedUser = $approvedUsers->get($id);
                    if (!$approvedUser) {
                        return [];
                    }
                    return [
                        'id' => $approvedUser->_id ?? '',
                        'name' => $approvedUser->first_name .  ' ' . $approvedUser->last_name ?? '',
                        'role' => $approvedUser->role->name ?? 'N/A'
                    ];
                })->values();
                return [
                    '_id' => $leave->id,
                    'user_id' => $leave->user_id,
                    'employee_name' => $user ? $user->first_name . ' ' . $user->last_name : 'Unknown User',
                    'email' => $user->email ?? '',
                    'designation' => $profile?->getDesignation?->name ?? '',
                    'department' => $profile?->department?->name ?? '',
                    'photo' => $profile?->photo ?? '',
                    'start_date' => $leave->start_date->format('d-m-Y'),
                    'end_date' => $leave->end_date->format('d-m-Y'),
                    'duration' => $leave->total_days . ($leave->total_days == 1 ? ' Day' : ' Days'),
                    'reason' => strip_tags($leave->reason),
                    'status' => $leave->leave_status,
                    'total_days' => $leave->total_days,
                    'total_days_description' => $leave->total_days_descriptions,
                    'emergency' => $leave->emergency,
                    'applied_on' => Carbon::parse($leave->created_at)->format('d-m-Y'),
                    'applied_at' => Carbon::parse($leave->created_at)->format('h:i:s A'),
                    'details' => $leave->details,
                    'approved_by' => $approvedByUsers,
                ];
            });

            $leavesRequests = pagination($leaves);
            return $this->successResponse($leavesRequests, 'Leave Request List', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while fetching leave requests', 500, [$e->getMessage()]);
        }
    }




    public function store(Request $request)
    {
        try {
            $user = $request->user();
            $authUser = Auth::user();
            if (!$user->hasPermission('apply_leaves')) {
                return $this->errorResponse('You do not have permission to apply leaves.', 403);
            }

            $tenantConfig = TenantConfig::where('tenant_id', $user->tenant_id)->first();
            $tenantConfig = $tenantConfig->config;

            $rules = [
                'leaveType' => 'required|string|in:oneday,moreday', // oneday or moreday
                'fromDate' => 'required|date',
                'toDate' => 'required|date|after_or_equal:fromDate',
                'title' => 'required|max:90|regex:/^[a-zA-Z0-9\.,-_ :]+$/',
                'reason' => 'required|max:2500000',
                'details' => ['required', function ($attribute, $value, $fail) {
                    if (is_string($value)) {
                        if (json_decode($value, true) === null) {
                            $fail("The {$attribute} field must be a valid JSON string.");
                        }
                    } elseif (!is_array($value)) {
                        $fail("The {$attribute} field must be a valid JSON array or string.");
                    }
                }],
                'updateFiles.*' => 'mimes:jpg,jpeg,png,csv,txt,xls,xlsx,pdf,doc,docs,zip,rar|max:2048',
            ];

            $validated = $request->validate($rules);

            // Normalize details into array
            $leave_details = is_string($request->details) ? json_decode($request->details, true) : $request->details;

            // ===== Ensure details dates are within fromDate / toDate =====
            $fromDate = Carbon::parse($request->fromDate)->format('Y-m-d');
            $toDate = Carbon::parse($request->toDate)->format('Y-m-d');
            foreach ($leave_details as $item) {
                $detailDate = Carbon::parse($item['date'])->format('Y-m-d');
                if ($detailDate < $fromDate || $detailDate > $toDate) {
                    return $this->errorResponse("Leave detail date {$detailDate} is outside the selected date range ($fromDate to $toDate).", 422);
                }
            }

            // ===== Tenant allowed leave types check ======
            $allowedLeaveTypes = array_map('strtoupper', array_column($tenantConfig['leave_types'] ?? [], 'name'));
            $allowedLeaveTypes[] = 'LWP'; // Always allow LWP
            foreach ($leave_details as $item) {
                $detailType = strtoupper($item['type'] ?? '');
                if (!in_array($detailType, $allowedLeaveTypes)) {
                    return $this->errorResponse("{$detailType} is not permitted by this tenant.", 422);
                }
            }

            // ===== Oneday/Moreday unique date & size validation =====
            $leaveTypeSubmitted = strtolower($request->leaveType);
            $numLeaveDetails = count($leave_details);
            $uniqueDates = array_unique(array_map(function ($item) {
                return Carbon::parse($item['date'])->format('Y-m-d');
            }, $leave_details));
            $numUniqueDates = count($uniqueDates);

            if ($leaveTypeSubmitted === 'oneday' && ($numLeaveDetails !== 1 || $numUniqueDates !== 1)) {
                return $this->errorResponse("Oneday leave type should contain exactly one date in details.", 422);
            }
            if ($leaveTypeSubmitted === 'moreday' && ($numLeaveDetails < 2 || $numUniqueDates < 2)) {
                return $this->errorResponse("Moreday leave type should contain two or more different dates in details.", 422);
            }
            if (!$user->hasPermission('apply_leaves')) {
                return $this->errorResponse('Unauthorized', 403);
            }
            if ($user->tenant_id !== $authUser->tenant_id) {
                return $this->errorResponse('Unauthorized: cross-tenant not permitted', 403);
            }
            if ($request->leaveType === 'PL' && !$user->hasPermission('apply-paid-leave')) {
                return $this->errorResponse('No permission for Paid Leave (PL).', 403);
            }

            // Profile & joining dates
            $profile = $user->profile;
            $joining_date = $profile->joining_date ?? null;
            $joining_date_carbon = $joining_date ? Carbon::parse($joining_date) : null;
            $emp_status = $profile->emp_status ?? null;
            $applied_dates_arr = [];

            // Probationary employee rules
            $probationTypes = ['probation', 'Probationary'];
            $isProbationary = in_array($emp_status, $probationTypes, true);
            if ($isProbationary && in_array('probation', $tenantConfig['employee_types'] ?? [])) {
                foreach ($leave_details as $item) {
                    $date = Carbon::parse($item['date']);
                    $day = $date->format('l');
                    if ($request->leaveType !== 'LWP' && in_array($day, ['Monday', 'Friday'])) {
                        return $this->errorResponse('Probationary employees may only apply LWP on Monday or Friday.', 422);
                    }
                    if ($day == 'Monday') {
                        $prevSaturday = $date->copy()->subDays(2)->toDateString();
                        $prevSunday = $date->copy()->subDay()->toDateString();
                        $dates = array_column($leave_details, 'date');
                        if (!in_array($prevSaturday, $dates) || !in_array($prevSunday, $dates)) {
                            return $this->errorResponse('Monday LWP must include prior Saturday and Sunday.', 422);
                        }
                    }
                    if ($day == 'Friday') {
                        $nextSaturday = $date->copy()->addDay()->toDateString();
                        $nextSunday = $date->copy()->addDays(2)->toDateString();
                        $dates = array_column($leave_details, 'date');
                        if (!in_array($nextSaturday, $dates) || !in_array($nextSunday, $dates)) {
                            return $this->errorResponse('Friday LWP must include next Saturday and Sunday.', 422);
                        }
                    }
                }
            }

            // Notice period rule
            $isNoticePeriod = ($emp_status === 'notice_period' || $emp_status === 'Notice period');
            if ($isNoticePeriod && $request->leaveType !== 'LWP') {
                return $this->errorResponse('Employees on notice period can only apply for LWP.', 422);
            }

            foreach ($leave_details as $item) {
                $date = Carbon::parse($item['date']);
                if ($joining_date_carbon && $date->lt($joining_date_carbon)) {
                    return $this->errorResponse("Cannot apply leave before your joining date.", 422);
                }
                $applied_dates_arr[] = $date->format('Y-m-d');
            }

            $holidays = Holiday::where('tenant_id', $user->tenant_id)->where('status', true)->get();
            $holiday_date_arr = [];
            foreach ($holidays as $holiday) {
                $period = CarbonPeriod::create(Carbon::parse($holiday->start_date), Carbon::parse($holiday->end_date));
                foreach ($period as $dateItem) {
                    if ($dateItem->format('N') < 6) {
                        $holiday_date_arr[] = $dateItem->format('Y-m-d');
                    }
                }
            }
            $holiday_date_arr = array_unique($holiday_date_arr);

            foreach ($leave_details as $item) {
                $date = Carbon::parse($item['date']);
                $date_str = $date->format('Y-m-d');
                if (in_array($date_str, $holiday_date_arr)) {
                    return $this->errorResponse("Cannot apply leave on holiday: {$date_str}", 422);
                }
                if (isset($tenantConfig['weekly_offs']) && in_array(strtolower($date->format('D')), $tenantConfig['weekly_offs'])) {
                    return $this->errorResponse("Cannot apply leave on configured weekly off: {$date_str}", 422);
                }
            }

            $approvedDatesList = $this->checkLeaveDateAcceptanceStatus($user->id, $applied_dates_arr, null);
            if (count($approvedDatesList) > 0) {
                $string = count($approvedDatesList) > 1 ? 'dates were' : 'date was';
                $dates_list = implode(', ', $approvedDatesList);
                return $this->errorResponse("{$dates_list} {$string} previously approved. Please remove them.", 422);
            }

            $duplicateDates = $this->checkPendingOrApprovedLeaves($user->id, $applied_dates_arr, $user->tenant_id, null);
            if (!empty($duplicateDates)) {
                $datesStr = implode(', ', $duplicateDates);
                return $this->errorResponse("You already have leave applied on these dates: {$datesStr}", 422);
            }

            // Calculate total_days (FULL DAY = 1, HALF DAY = 0.5)
            $total_days = 0;
            foreach ($leave_details as $item) {
                $session = strtoupper($item['session']);
                $total_days += (strpos($session, 'HALF') !== false) ? 0.5 : 1;
            }

            // Check leave balance
            $leaveBalance = $user->leaveBalance()->latest()->first();
            $balancedLeavesArray = $leaveBalance ? array_change_key_case($leaveBalance->balanced_leaves, CASE_UPPER) : [];

            $requestedLeavesCount = [];
            foreach ($leave_details as $leaveDetail) {
                $type = strtoupper($leaveDetail['type']);
                $session = strtoupper($leaveDetail['session'] ?? '');
                $requestedLeavesCount[$type] = ($requestedLeavesCount[$type] ?? 0) + (strpos($session, 'HALF') !== false ? 0.5 : 1);
            }

            foreach ($requestedLeavesCount as $type => $count) {
                if (!in_array($type, $allowedLeaveTypes)) {
                    return $this->errorResponse("Leave type {$type} is not allowed for your tenant.", 422);
                }
                if ($type !== 'LWP') {
                    $userBalance = $balancedLeavesArray[$type] ?? 0;
                    if ($userBalance < $count) {
                        return $this->errorResponse("You do not have sufficient balance for {$type} leave.", 422);
                    }
                }
            }

            // Salary hold logic
            $salaryHoldEnabled = $tenantConfig['salary_hold_rule']['enabled'] ?? false;
            $holdAfterDays = (int)($tenantConfig['salary_hold_rule']['hold_after_days'] ?? 3);
            $pendingLeaves = Leave::where('user_id', $user->id)
                ->whereIn('leave_status', [1, 2])
                ->get();
            $pendingDaysTotal = 0;
            foreach ($pendingLeaves as $leave) {
                $pendingDaysTotal += $leave->total_days ?? count($leave->details ?? []);
            }
            $totalLeaveIncludingNew = $pendingDaysTotal + $total_days;
            $salary_hold = $salaryHoldEnabled && $totalLeaveIncludingNew > $holdAfterDays;

            $filePaths = [];
            if ($request->hasFile('updateFiles')) {
                $files = $request->file('updateFiles');
                if (!is_array($files)) $files = [$files];
                foreach ($files as $file) {
                    $filename = uniqid() . '_' . preg_replace('/\s+/', '_', $file->getClientOriginalName());
                    $path = $file->storeAs('leaves', $filename, 'public');
                    $filePaths[] = $path;
                }
            } else {
                $filePaths = null;
            }


            // Create leave record
            $leave = Leave::create([
                'user_id' => $user->id,
                'leave_type' => $request->leaveType,
                'start_date' => $fromDate,
                'end_date' => $toDate,
                'details' => $leave_details,
                'title' => $request->title,
                'reason' => $request->reason,
                'emergency' => filter_var($request->input('emergency', false), FILTER_VALIDATE_BOOLEAN),
                'total_days_description' => $request->total_days_description ?? '',
                'total_days' => $total_days,
                'leave_status' => 1,
                'old_leave_status' => filter_var($request->input('old_leave_status', false), FILTER_VALIDATE_BOOLEAN),
                'files' => $filePaths,
                'salary_hold' => $salary_hold,
                'tenant_id' => $user->tenant_id
            ]);


            try {

                $email_notification_status = $tenantConfig->email_notification_status ?? 'No';
                $timeoff_mail = $tenantConfig->timeoff_mail ?? '';

                $notify_type = "LeaveRequest";
                $title = $leave->title;
                $notify_type_details_id = $leave->_id ?? $leave->id;

                $info = [
                    "first_name" => $user->first_name,
                    "last_name"  => $user->last_name,
                    "photo"      => $user->profile->photo ?? '',
                    "info"       => $title,
                    "notify_type" => $notify_type,
                    "notify_type_details_id" => $notify_type_details_id
                ];

                $reporterIds = getReporterIds($user);
                $users = User::whereIn('_id', $reporterIds)->get();


                // Receiver emails
                $sender_email = $user->email ?? '';
                $host = request()->getHost();
                $receiver_email_list = [$timeoff_mail];

                if ($host === "attendance.klizos.com") {
                    $reportersEmails = getReceiverEmailList($user);
                    if (!empty($reportersEmails)) {
                        $receiver_email_list = array_merge($receiver_email_list, $reportersEmails);
                    }
                }
                $receiver_email_list = array_unique(array_filter($receiver_email_list));

                // CC Emails
                $cc_mails = [];
                foreach ($users as $oneUser) {
                    if (!in_array($oneUser->email, $receiver_email_list)) {
                        $cc_mails[] = $oneUser->email;
                    }
                }
                if (!empty($sender_email) && !empty($receiver_email_list) && $email_notification_status === 'Yes') {
                    $leaveData = Leave::where('_id', $notify_type_details_id)
                        ->with('user')
                        ->first();
                    $self_reply = false;
                    $reply_data = null;
                    $management_user = null;

                    $this->sendLeaveNotificationMail(
                        $notify_type,
                        $info,
                        $sender_email,
                        $receiver_email_list,
                        $leaveData,
                        $cc_mails,
                        $self_reply,
                        $reply_data,
                        $management_user,
                        null,
                        null,
                        $timeoff_mail,
                        null,
                        false,
                    );
                }
                Notification::send($users, new Notifications($info));
                //  broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
            } catch (\Throwable $e) {
                Log::error('Leave notification failed: ' . $e->getMessage());
            }

            return $this->successResponse($leave, 'Leave Applied Successfully', 200);
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $user = $request->user();
            $authUser = Auth::user();
            $leave = Leave::find($id);
            if (!$user->hasPermission('leave_edit')) {
                return $this->errorResponse('You do not have permission to edit leaves.', 403);
            }
            if ($leave->user_id !== $user->id) {
                return $this->errorResponse('You do not have permission to update others leave.', 403);
            }
            if (!in_array($leave->leave_status, [1])) {
                return $this->errorResponse('This leave cannot be modified as it has been finalized.', 422);
            }
            if (!$user->hasPermission('apply_leaves')) {
                return $this->errorResponse('You do not have permission to update leaves.', 403);
            }

            $tenant = Tenant::find($user->tenant_id);
            $tenantConfig = $tenant ? $tenant->tenantConfig->config : null;
            $rules = [
                'leaveType' => 'required|string|in:oneday,moreday',
                'fromDate' => 'required|date',
                'toDate' => 'required|date|after_or_equal:fromDate',
                'title' => 'required|max:90|regex:/^[a-zA-Z0-9\.,-_ :]+$/',
                'reason' => 'required|max:2500000',
                'details' => ['required', function ($attribute, $value, $fail) {
                    if (is_string($value)) {
                        if (json_decode($value, true) === null) {
                            $fail("The {$attribute} field must be a valid JSON string.");
                        }
                    } elseif (!is_array($value)) {
                        $fail("The {$attribute} field must be a valid JSON array or string.");
                    }
                }],
                'updateFiles.*' => 'mimes:jpg,jpeg,png,csv,txt,xls,xlsx,pdf,doc,docs,zip,rar|max:2048',
                'removeFiles' => 'sometimes|array',
                'removeFiles.*' => 'string'
            ];

            $validated = $request->validate($rules);
            $leave_details = is_string($request->details) ? json_decode($request->details, true) : $request->details;
            $fromDate = Carbon::parse($request->fromDate)->format('Y-m-d');
            $toDate = Carbon::parse($request->toDate)->format('Y-m-d');
            foreach ($leave_details as $item) {
                $detailDate = Carbon::parse($item['date'])->format('Y-m-d');
                if ($detailDate < $fromDate || $detailDate > $toDate) {
                    return $this->errorResponse("Leave detail date {$detailDate} is outside the selected date range ($fromDate to $toDate).", 422);
                }
            }

            $allowedLeaveTypes = array_map('strtoupper', array_column($tenantConfig['leave_types'] ?? [], 'name'));
            $allowedLeaveTypes[] = 'LWP';
            foreach ($leave_details as $item) {
                $detailType = strtoupper($item['type'] ?? '');
                if (!in_array($detailType, $allowedLeaveTypes)) {
                    return $this->errorResponse("{$detailType} is not permitted by this tenant.", 422);
                }
            }

            $leaveTypeSubmitted = strtolower($request->leaveType);
            $numLeaveDetails = count($leave_details);
            $uniqueDates = array_unique(array_map(function ($item) {
                return Carbon::parse($item['date'])->format('Y-m-d');
            }, $leave_details));
            $numUniqueDates = count($uniqueDates);

            if ($leaveTypeSubmitted === 'oneday' && ($numLeaveDetails !== 1 || $numUniqueDates !== 1)) {
                return $this->errorResponse("Oneday leave type should contain exactly one date in details.", 422);
            }
            if ($leaveTypeSubmitted === 'moreday' && ($numLeaveDetails < 2 || $numUniqueDates < 2)) {
                return $this->errorResponse("Moreday leave type should contain two or more different dates in details.", 422);
            }

            if ($user->tenant_id !== $authUser->tenant_id) {
                return $this->errorResponse('Unauthorized: cross-tenant not permitted', 403);
            }
            $profile = $user->profile;
            $joining_date = $profile->joining_date ?? null;
            $joining_date_carbon = $joining_date ? Carbon::parse($joining_date) : null;
            $emp_status = $profile->emp_status ?? null;
            $applied_dates_arr = [];

            $probationTypes = ['probation', 'Probationary'];
            $isProbationary = in_array($emp_status, $probationTypes, true);
            if ($isProbationary && in_array('probation', $tenantConfig['employee_types'] ?? [])) {
                foreach ($leave_details as $item) {
                    $date = Carbon::parse($item['date']);
                    $day = $date->format('l');
                    if ($request->leaveType !== 'LWP' && in_array($day, ['Monday', 'Friday'])) {
                        return $this->errorResponse('Probationary employees may only apply LWP on Monday or Friday.', 422);
                    }
                    if ($day == 'Monday') {
                        $prevSaturday = $date->copy()->subDays(2)->toDateString();
                        $prevSunday = $date->copy()->subDay()->toDateString();
                        $dates = array_column($leave_details, 'date');
                        if (!in_array($prevSaturday, $dates) || !in_array($prevSunday, $dates)) {
                            return $this->errorResponse('Monday LWP must include prior Saturday and Sunday.', 422);
                        }
                    }
                    if ($day == 'Friday') {
                        $nextSaturday = $date->copy()->addDay()->toDateString();
                        $nextSunday = $date->copy()->addDays(2)->toDateString();
                        $dates = array_column($leave_details, 'date');
                        if (!in_array($nextSaturday, $dates) || !in_array($nextSunday, $dates)) {
                            return $this->errorResponse('Friday LWP must include next Saturday and Sunday.', 422);
                        }
                    }
                }
            }

            $isNoticePeriod = ($emp_status === 'notice_period' || $emp_status === 'Notice period');
            if ($isNoticePeriod && $request->leaveType !== 'LWP') {
                return $this->errorResponse('Employees on notice period can only apply for LWP.', 422);
            }

            foreach ($leave_details as $item) {
                $date = Carbon::parse($item['date']);
                if ($joining_date_carbon && $date->lt($joining_date_carbon)) {
                    return $this->errorResponse("Cannot apply leave before your joining date.", 422);
                }
                $applied_dates_arr[] = $date->format('Y-m-d');
            }
            $holidays = Holiday::where('tenant_id', $user->tenant_id)->where('status', true)->get();
            $holiday_date_arr = [];
            foreach ($holidays as $holiday) {
                $period = CarbonPeriod::create(Carbon::parse($holiday->start_date), Carbon::parse($holiday->end_date));
                foreach ($period as $dateItem) {
                    if ($dateItem->format('N') < 6) {
                        $holiday_date_arr[] = $dateItem->format('Y-m-d');
                    }
                }
            }
            $holiday_date_arr = array_unique($holiday_date_arr);
            foreach ($leave_details as $item) {
                $date = Carbon::parse($item['date']);
                $date_str = $date->format('Y-m-d');
                if (in_array($date_str, $holiday_date_arr)) {
                    return $this->errorResponse("Cannot apply leave on holiday: {$date_str}", 422);
                }
                if (isset($tenantConfig['weekly_offs']) && in_array(strtolower($date->format('D')), $tenantConfig['weekly_offs'])) {
                    return $this->errorResponse("Cannot apply leave on configured weekly off: {$date_str}", 422);
                }
            }

            $originalLeaveDates = [];
            if ($leave->details) {
                foreach ($leave->details as $detail) {
                    $originalLeaveDates[] = Carbon::parse($detail['date'])->format('Y-m-d');
                }
            }

            $duplicateDates = $this->checkPendingOrApprovedLeaves($user->id, $applied_dates_arr, $user->tenant_id, $leave->id);
            if (!empty($duplicateDates)) {
                $datesStr = implode(', ', $duplicateDates);
                return $this->errorResponse("You already have leave applied on these dates: {$datesStr}", 422);
            }

            $total_days = 0;
            foreach ($leave_details as $item) {
                $session = strtoupper($item['session']);
                $total_days += (strpos($session, 'HALF') !== false) ? 0.5 : 1;
            }


            $leaveBalance = $user->leaveBalance()->latest()->first();
            $balancedLeavesArray = $leaveBalance ? array_change_key_case($leaveBalance->balanced_leaves, CASE_UPPER) : [];

            $originalRequestedLeavesCount = [];
            if ($leave->details) {
                foreach ($leave->details as $leaveDetail) {
                    $type = strtoupper($leaveDetail['type']);
                    $session = strtoupper($leaveDetail['session'] ?? '');
                    $originalRequestedLeavesCount[$type] = ($originalRequestedLeavesCount[$type] ?? 0) + (strpos($session, 'HALF') !== false ? 0.5 : 1);
                }
            }

            $newRequestedLeavesCount = [];
            foreach ($leave_details as $leaveDetail) {
                $type = strtoupper($leaveDetail['type']);
                $session = strtoupper($leaveDetail['session'] ?? '');
                $newRequestedLeavesCount[$type] = ($newRequestedLeavesCount[$type] ?? 0) + (strpos($session, 'HALF') !== false ? 0.5 : 1);
            }

            foreach ($newRequestedLeavesCount as $type => $count) {
                if (!in_array($type, $allowedLeaveTypes)) {
                    return $this->errorResponse("Leave type {$type} is not allowed for your tenant.", 422);
                }
            }
            foreach ($newRequestedLeavesCount as $type => $newCount) {
                if ($type !== 'LWP') {
                    $originalCount = $originalRequestedLeavesCount[$type] ?? 0;
                    $additionalRequired = $newCount - $originalCount;

                    if ($additionalRequired > 0) {
                        $userBalance = $balancedLeavesArray[$type] ?? 0;
                        if ($userBalance < $additionalRequired) {
                            return $this->errorResponse("You do not have sufficient balance for additional {$type} leave days.", 422);
                        }
                    }
                }
            }

            $salaryHoldEnabled = $tenantConfig['salary_hold_rule']['enabled'] ?? false;
            $holdAfterDays = (int)($tenantConfig['salary_hold_rule']['hold_after_days'] ?? 3);
            $pendingLeaves = Leave::where('user_id', $user->id)
                ->whereIn('leave_status', [1, 2])
                ->where('id', '!=', $leave->id)
                ->get();
            $pendingDaysTotal = 0;
            foreach ($pendingLeaves as $pendingLeave) {
                $pendingDaysTotal += $pendingLeave->total_days ?? count($pendingLeave->details ?? []);
            }
            $totalLeaveIncludingUpdated = $pendingDaysTotal + $total_days;
            $salary_hold = $salaryHoldEnabled && $totalLeaveIncludingUpdated > $holdAfterDays;
            $currentFiles = is_array($leave->files) ? $leave->files : [];

            if ($request->hasFile('updateFiles')) {
                $files = $request->file('updateFiles');
                if (!is_array($files)) $files = [$files];
                foreach ($files as $file) {
                    $filename = uniqid() . '_' . preg_replace('/\s+/', '_', $file->getClientOriginalName());
                    $path = $file->storeAs('leaves', $filename, 'public');
                    $currentFiles[] = $path;
                }
            }

            $finalFiles = !empty($currentFiles) ? array_values($currentFiles) : null;
            $leave->update([
                'leave_type' => $request->leaveType,
                'start_date' => $fromDate,
                'end_date' => $toDate,
                'details' => $leave_details,
                'title' => $request->title,
                'reason' => $request->reason,
                'emergency' => filter_var($request->input('emergency', $leave->emergency), FILTER_VALIDATE_BOOLEAN),
                'total_days_description' => $request->total_days_description ?? $leave->total_days_description,
                'total_days' => $total_days,
                'files' => $finalFiles,
                'salary_hold' => $salary_hold,
                'updated_at' => now()
            ]);

            try {
                $tenantConfig = TenantConfig::where('tenant_id', $user->tenant_id)->first();
                $email_notification_status = $tenantConfig->email_notification_status ?? 'No';
                $timeoff_mail = $tenantConfig->timeoff_mail ?? '';

                $notify_type = "LeaveRequestUpdated";
                $title = $leave->title;
                $notify_type_details_id = $leave->_id ?? $leave->id;

                $info = [
                    "first_name" => $user->first_name,
                    "last_name"  => $user->last_name,
                    "photo"      => $user->profile->photo ?? '',
                    "info"       => $title,
                    "notify_type" => $notify_type,
                    "notify_type_details_id" => $notify_type_details_id
                ];



                $reporterIds = getReporterIds($user);
                $users = User::whereIn('_id', $reporterIds)->get();
                $sender_email = $user->email ?? '';
                $host = request()->getHost();
                $receiver_email_list = [$timeoff_mail];

                if ($host === config('constant.host')) {
                    $reportersEmails = getReceiverEmailList($user);
                    if (!empty($reportersEmails)) {
                        $receiver_email_list = array_merge($receiver_email_list, $reportersEmails);
                    }
                }
                $receiver_email_list = array_unique(array_filter($receiver_email_list));

                $cc_mails = [];
                foreach ($users as $oneUser) {
                    if (!in_array($oneUser->email, $receiver_email_list)) {
                        $cc_mails[] = $oneUser->email;
                    }
                }

                if (!empty($sender_email) && !empty($receiver_email_list) && $email_notification_status === 'Yes') {
                    $leaveData = Leave::where('_id', $notify_type_details_id)
                        ->with('user')
                        ->first();
                    $self_reply = false;
                    $reply_data = null;
                    $management_user = null;

                    $this->sendLeaveNotificationMail(
                        $notify_type,
                        $info,
                        $sender_email,
                        $receiver_email_list,
                        $leaveData,
                        $cc_mails,
                        $self_reply,
                        $reply_data,
                        $management_user,
                        null,
                        null,
                        $timeoff_mail,
                        null,
                        false,
                    );
                }

                Notification::send($users, new Notifications($info));
                //  broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
            } catch (\Throwable $e) {
                Log::error('Leave update notification failed: ' . $e->getMessage());
            }

            return $this->successResponse($leave->fresh(), 'Leave Updated Successfully');
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();

        if (!$user->hasPermission('leave_edit')) {
            return $this->errorResponse('You do not have permission to edit leaves.', 403);
        }
        $leave = Leave::where('_id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->with([
                'user:_id,first_name,last_name,email',
                'user.profile.getDesignation:designation_id,name'
            ])
            ->first();

        if (!$leave) {
            return $this->errorResponse('Leave not found.', 404);
        }
        $recentLeaves = Leave::where('user_id', $leave->user_id)
            ->where('tenant_id', $user->tenant_id)
            ->orderBy('created_at', 'desc')
            ->take(5)
            ->get(['_id', 'leave_type', 'details', 'total_days', 'leave_status', 'created_at'])
            ->map(function ($item) {
                return [
                    '_id'          => $item->_id,
                    'leave_type'   => $item->leave_type,
                    'details'     => $item->details,
                    'total_days'   => $item->total_days,
                    'leave_status' => $item->leave_status,
                    'applied_date' => \Carbon\Carbon::parse($item->created_at)->format('d-m-Y'),
                ];
            });
        $leave->recent_leaves = $recentLeaves;

        return $this->successResponse($leave, 'Leave retrieved successfully');
    }





    public function getLeaveTypes(Request $request)
    {
        $user = $request->user();
        try {
            $tenantId = $user->tenant_id;
            $configs = TenantConfig::raw(function ($collection) use ($tenantId) {
                return $collection->aggregate([
                    [
                        '$match' => [
                            'tenant_id' => $tenantId
                        ]
                    ],
                    [
                        '$project' => [
                            'leave_types' => '$config.leave_types',
                            '_id' => 0
                        ]
                    ]
                ]);
            });

            $configs = iterator_to_array($configs, false);
            if (empty($configs) || !isset($configs[0]['leave_types'])) {
                return $this->errorResponse('Leave types not configured.', 404);
            }
            $leaveTypes = $configs[0]['leave_types'];

            return $this->successResponse($leaveTypes, 'Leave types fetched successfully.');
        } catch (\Exception $e) {
            return $this->errorResponse('Error fetching leave types: ' . $e->getMessage(), 500);
        }
    }



    public function approvedLeavesDetailsInSelectedMonth(Request $request)
    {

        //$user = $request->user();
        $user_id = $request->userId ?? '';
        $leave_id = $request->leave_id ?? '';

        $leave_start_date = $request->leave_start_date ?? '';
        $leave_end_date = $request->leave_end_date ?? '';

        if ($leave_start_date == '' || $leave_end_date == '') {
            return $this->errorResponse('leave_start_date and leave_end_date required!', 404);
        }

        $leave_start_date_first = Carbon::parse($leave_start_date)->startOfMonth();
        $leave_start_date_last = Carbon::parse($leave_start_date)->endOfMonth();

        $leave_start_date_month = Carbon::parse($leave_start_date)->format('M');
        $leave_start_date_month_val = Carbon::parse($leave_start_date)->month;
        $leave_start_date_year = Carbon::parse($leave_start_date)->year;

        $leave_end_date_first = Carbon::parse($leave_end_date)->startOfMonth();
        $leave_end_date_last = Carbon::parse($leave_end_date)->endOfMonth();

        $leave_end_date_month = Carbon::parse($leave_end_date)->format('M');
        $leave_end_date_month_val = Carbon::parse($leave_end_date)->month;
        $leave_end_date_year = Carbon::parse($leave_end_date)->year;

        $flag = false;
        if ($leave_start_date_month == $leave_end_date_month  && $leave_start_date_year == $leave_end_date_year) {
            $flag = true;
        }
        // dd($leave_start_date_first,$leave_end_date_last);

        $leaves = Leave::where("user_id", $user_id)->where('leave_status', 2)
            //->whereDate('start_date','>=', $leave_start_date_first)
            //->whereDate('end_date','<=', $leave_end_date_last)
            ->whereDate('details.date', '>=', $leave_start_date_first)
            ->whereDate('details.date', '<=', $leave_end_date_last)
            ->get();

        $totalLeave = [];
        $leave_month_arr = [];
        $type_arr = ['CL', 'SL', 'LWP', 'ULWP'];

        foreach ($leaves as $appliedLeave) {

            foreach ($appliedLeave->details as $aleave) {
                $leave_month = Carbon::parse($aleave['date'])->format('M');
                $leave_month_val = Carbon::parse($aleave['date'])->month;

                if ($leave_start_date_month_val <= $leave_month_val &&  $leave_month_val <= $leave_end_date_month_val) {
                    if ($aleave['session'] == 'FULL DAY') {
                        $totalLeave[$leave_month][$aleave['type']] = ($totalLeave[$leave_month][$aleave['type']] ?? 0)  + 1;
                    } else {
                        $totalLeave[$leave_month][$aleave['type']] = ($totalLeave[$leave_month][$aleave['type']] ?? 0) + 0.5;
                    }
                    if (!in_array($leave_month, $leave_month_arr)) {
                        array_push($leave_month_arr, $leave_month);
                    }
                }
            }
        }

        if (count($leave_month_arr) == 0) {
            $totalLeave[$leave_start_date_month]['CL'] = 0;
            $totalLeave[$leave_start_date_month]['SL'] = 0;
            $totalLeave[$leave_start_date_month]['LWP'] = 0;
            $totalLeave[$leave_start_date_month]['ULWP'] = 0;

            if ($flag == false) {
                $totalLeave[$leave_end_date_month]['CL'] = 0;
                $totalLeave[$leave_end_date_month]['SL'] = 0;
                $totalLeave[$leave_end_date_month]['LWP'] = 0;
                $totalLeave[$leave_start_date_month]['ULWP'] = 0;
            }
        } else {

            foreach ($leave_month_arr as $item) {

                foreach ($type_arr as $type) {
                    if (!array_key_exists($type,  $totalLeave[$item])) {
                        $totalLeave[$item][$type] = 0;
                    }
                }
            }

            if (!in_array($leave_start_date_month, $leave_month_arr)) {

                $totalLeave[$leave_start_date_month]['CL'] = 0;
                $totalLeave[$leave_start_date_month]['SL'] = 0;
                $totalLeave[$leave_start_date_month]['LWP'] = 0;
                $totalLeave[$leave_start_date_month]['ULWP'] = 0;
            }

            if (!in_array($leave_end_date_month, $leave_month_arr)) {

                $totalLeave[$leave_end_date_month]['CL'] = 0;
                $totalLeave[$leave_end_date_month]['SL'] = 0;
                $totalLeave[$leave_end_date_month]['LWP'] = 0;
                $totalLeave[$leave_end_date_month]['ULWP'] = 0;
            }
        }

        // sorting
        $sorted_leaves = [];

        foreach ($totalLeave as $key => $eachMonthData) {

            foreach ($type_arr as $ind_type) {
                foreach ($eachMonthData as $type => $leaveCount) {
                    if ($ind_type == $type) {
                        $sorted_leaves[$key][$ind_type] = $leaveCount;
                    }
                }
            }
        }

        return response()->json([
            'month_leaves_details' => $sorted_leaves,
            // 'leaves' => $leaves,
            'success' => true
        ]);
    }

    private function calculateTotalDays($startDate, $endDate, $details)
    {
        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);
        $totalDays = $start->diffInDays($end) + 1; // Include both start and end dates
        $halfDayCount = 0;

        foreach ($details as $detail) {
            if ($detail['type'] === 'half_day') {
                $halfDayCount++;
            }
        }

        return $totalDays - $halfDayCount / 2;
    }


    //     // Helper method to get session type from details
    private function getSessionType($details)
    {
        if (is_array($details) && !empty($details)) {
            foreach ($details as $detail) {
                if (isset($detail['session'])) {
                    return $detail['session'];
                }
            }
        }
        return 'FULL DAY';
    }



    public function todayLeaveList(Request $request)
    {
        $authUser = Auth::user();
        $today     = now()->format('Y-m-d');
        $tenantId  = $authUser->tenant_id ?? null;

        // 1) Approved leaves applied by users
        $leaves = Leave::where('details.date', $today)
            ->where('leave_status', 2) // approved
            ->where('tenant_id', $tenantId)
            ->with([
                'user:_id,first_name,last_name',
                'user.profile:user_id,designation,photo'
                    . ',custom_start_time,custom_end_time,shift,tenant_id'
                    . '|getDesignation:designation_id,name'
            ])
            ->get(['_id', 'user_id', 'leave_type', 'start_date', 'end_date', 'details', 'tenant_id']);

        $leavesTransformed = $leaves->map(function ($leave) {
            $firstDetail = collect($leave->details)->first();
            return [
                '_id'           => $leave->_id ?? null,
                'user_id'       => $leave->user_id,
                'first_name'    => $leave->user->first_name,
                'last_name'     => $leave->user->last_name,
                'photo'         => optional($leave->user->profile)->photo,
                'designation'   => optional(optional($leave->user->profile)->getDesignation)->name,
                'leave_type'    => $leave->leave_type ?? 'oneday',
                'start_date'    => $leave->start_date,
                'end_date'      => $leave->end_date,
                'details'       => $leave->details,
                'session_type'  => strtoupper($firstDetail['session'] ?? 'FULL DAY'),
                'system_generated' => false,
                'attendance_status' => null,
                'uninformed'    => false,
            ];
        });

        // 2) Build system-generated entries for everyone else
        $allUsers = User::where('is_active', true)
            ->where('tenant_id', $tenantId)
            ->with([
                'profile' => function ($q) {
                    $q->select('user_id', 'designation', 'photo', 'custom_start_time', 'custom_end_time', 'shift', 'tenant_id')
                        ->with(['getDesignation' => fn($qq) => $qq->select('designation_id', 'name')]);
                }
            ])
            ->select('_id', 'first_name', 'last_name')
            ->get();

        $todayAttendance = Attendance::whereDate('date', $today)
            ->whereIn('user_id', $allUsers->pluck('_id'))
            ->get(['user_id', 'shift', 'time'])
            ->groupBy('user_id');

        $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first(['config']);
        $thresholds   = data_get($tenantConfig, 'config.thresholds.details', []);

        $alreadyOnLeaveUserIds = $leaves->pluck('user_id')->all();
        $systemGeneratedLeaves = [];

        foreach ($allUsers as $u) {
            if (in_array($u->_id, $alreadyOnLeaveUserIds) || !$u->profile) continue;

            $attn = $todayAttendance->get($u->_id, collect());
            $status = $this->calculateAttendanceStatus($u->profile, $attn, $today, $tenantId, $thresholds);

            if ($status['create_leave']) {
                $systemGeneratedLeaves[] = [
                    '_id'              => null,
                    'user_id'          => $u->_id,
                    'first_name'       => $u->first_name,
                    'last_name'        => $u->last_name,
                    'photo'            => optional($u->profile)->photo,
                    'designation'      => optional($u->profile->getDesignation)->name,
                    'leave_type'       => 'oneday',
                    'start_date'       => $today,
                    'end_date'         => $today,
                    'details'          => [[
                        'type'    => $status['type'],
                        'date'    => $today,
                        'session' => $status['session']
                    ]],
                    'session_type'     => $status['session'],
                    'title'            => $status['title'],
                    'reason'           => $status['reason'],
                    'total_days'       => $status['total_days'],
                    'leave_status'     => 2,
                    'system_generated' => true,
                    'attendance_status' => $status['status'],
                    'uninformed'       => in_array($status['status'], ['Half Day Absent', 'Full Day Absent']),
                ];
            }
        }

        // 3) Merge + filter
        // $systemGeneratedLeaves = collect($systemGeneratedLeaves);
        $all = $leaves->toBase()->merge($systemGeneratedLeaves);

        $filter = $request->get('filter'); // 'full_day' | 'half_day' | 'uninformed'
        if ($filter) {
            $all = $all->filter(function ($row) use ($filter) {
                if ($filter === 'uninformed') {
                    return (bool) $row['uninformed'];
                }
                $sessionNeeded = $filter === 'half_day' ? 'HALF DAY' : 'FULL DAY';
                return strtoupper($row['session_type']) === $sessionNeeded;
            });
        }

        // 4) Pagination
        $perPage = 5;
        $page    = max(1, (int) $request->get('page', 1));
        $total   = $all->count();
        $data    = $all->slice(($page - 1) * $perPage, $perPage)->values();

        return $this->successResponse([
            'current_page' => $page,
            'data'         => $data,
            'total'        => $total,
            'per_page'     => $perPage,
            'last_page'    => (int) ceil($total / $perPage),
            'has_more'     => $page < ceil($total / $perPage),
            'filter'       => $filter,
        ], 'Today leave list fetched successfully');
    }



    private function calculateAttendanceStatus($profile, $userAttendance, $today, $tenantId, $thresholds)
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $now = now($tz);
        $customStartTime = $profile->custom_start_time ?? '11:00 AM';

        $grace   = (int) ($thresholds['grace_period'] ?? 0);
        $halfT   = (int) ($thresholds['half_day_threshold'] ?? 0);
        $fullT   = (int) ($thresholds['full_day_threshold'] ?? 0);
        $halfDayHours = floor($halfT / 60);
        $halfDayMinutes = $halfT % 60;
        $fullDayHours = floor($fullT / 60);
        $fullDayMinutes = $fullT % 60;

        $startTime = rescue(
            fn() => Carbon::createFromFormat('h:i A', $customStartTime, $tz),
            Carbon::today($tz)->setTime(11, 0),
            false
        );

        $todayStart = Carbon::today($tz)->setTime($startTime->hour, $startTime->minute);
        $minsAfter  = $todayStart->diffInMinutes($now, false);

        $hasStart = $userAttendance->where('shift', 'start')->isNotEmpty();

        // Full day absent (uninformed)
        if ($fullT && $minsAfter >= $fullT && !$hasStart) {
            return [
                'create_leave' => true,
                'status'       => 'Full Day Absent',
                'type'         => 'AL',
                'session'      => 'FULL DAY',
                'title'        => 'System Generated - Full Day Absent',
                'reason'       => "No clock-in and exceeded {$fullDayHours} hours {$fullDayMinutes} mins after {$customStartTime}",
                'total_days'   => '1'
            ];
        }

        // Half day absent (uninformed)
        if ($halfT && $minsAfter >= $halfT && !$hasStart) {
            return [
                'create_leave' => true,
                'status'       => 'Half Day Absent',
                'type'         => 'AL',
                'session'      => 'HALF DAY',
                'title'        => 'System Generated - Half Day Absent',
                'reason'       => "No clock-in and exceeded {$halfDayHours} hours {$halfDayMinutes} mins after {$customStartTime}",
                'total_days'   => '0.5'
            ];
        }

        // Clock-in path
        if ($hasStart) {
            $startAttendance = $userAttendance->where('shift', 'start')->first();
            $clockIn = Carbon::createFromTimestamp($startAttendance->time, $tz);
            $minutesLate = $todayStart->diffInMinutes($clockIn, false);

            if ($clockIn->lt($todayStart)) {
                return [
                    'create_leave' => false,
                    'status'       => 'Present (Early)',
                    'type'         => null,
                    'session'      => null,
                    'title'        => null,
                    'reason'       => null,
                    'total_days'   => '0'
                ];
            }

            if ($minutesLate > $grace) {
                // Late marker (no balance deduction by default)
                return [
                    'create_leave' => true,
                    'status'       => 'Late Arrival',
                    'type'         => 'LT',
                    'session'      => 'FULL DAY',
                    'title'        => 'System Generated - Late Arrival',
                    'reason'       => "Clocked in {$minutesLate} mins late (exp: {$customStartTime}, actual: {$clockIn->format('h:i A')})",
                    'total_days'   => '0'
                ];
            }

            return [
                'create_leave' => false,
                'status'       => 'Present',
                'type'         => null,
                'session'      => null,
                'title'        => null,
                'reason'       => null,
                'total_days'   => '0'
            ];
        }

        return [
            'create_leave' => false,
            'status'       => 'Waiting',
            'type'         => null,
            'session'      => null,
            'title'        => null,
            'reason'       => null,
            'total_days'   => '0'
        ];
    }


    public function acceptSystemGeneratedLeave(Request $request)
    {
        $request->validate([
            'user_id' => 'required|string',
            'date'    => 'required|date_format:Y-m-d',
            'session' => 'required|in:FULL DAY,HALF DAY',
            'leave_type' => 'nullable|in:CL,SL,LWP'
        ]);

        $currentUser = Auth::user();
        $tenantId    = $currentUser->tenant_id;

        // Find the target employee + config
        $employee = User::with('profile')->where('_id', $request->user_id)
            ->where('tenant_id', $tenantId)->firstOrFail();

        $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first(['config']);
        $thresholds   = data_get($tenantConfig, 'config.thresholds.details', []);

        // Recompute status for that day (safety)
        $attn = Attendance::whereDate('date', $request->date)
            ->where('user_id', $employee->_id)->get(['user_id', 'shift', 'time'])->groupBy('user_id');

        $status = $this->calculateAttendanceStatus($employee->profile, $attn->get($employee->_id, collect()), $request->date, $tenantId, $thresholds);

        // Only accept if it was a generated absence (Half/Full) OR you choose to convert Late to leave
        if (!in_array($status['status'], ['Half Day Absent', 'Full Day Absent', 'Late Arrival'])) {
            return $this->errorResponse('Nothing to accept for this user/date.', 422);
        }

        $requestedDays = $request->session === 'HALF DAY' ? 0.5 : 1.0;


        DB::beginTransaction();
        try {
            // Create a proper Leave row (approved)
            $leave = new Leave();
            $leave->user_id     = $employee->_id;
            $leave->tenant_id   = $tenantId;
            $leave->leave_type  = 'oneday';
            $leave->start_date  = $request->date;
            $leave->end_date    = $request->date;
            $leave->details     = [[
                'type'    => $request->type,
                'date'    => $request->date,
                'session' => $request->session
            ]];
            $leave->title       = $status['title'] ?? 'System Accepted Leave';
            $leave->reason      = $status['reason'] ?? 'Accepted system generated leave';
            $leave->total_days  = $requestedDays;
            $leave->leave_status = 2; // approved
            $leave->save();

            // Deduct balance
            $this->applyBalanceChange($leave, $tenantId, $approve = true);

            DB::commit();

            return $this->successResponse($leave, 'Dynamic leave accepted successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            return $this->errorResponse('Failed to accept dynamic leave.', 500);
        }
    }

    private function applyBalanceChange(Leave $leave, string $tenantId, bool $approve, ?bool $wasPreviouslyApproved = null)
    {

        $currentUser = Auth::user();

        $balanceRecord = BalancedLeaves::where('user_id', $leave->user_id)
            ->where('tenant_id', $tenantId)
            ->lockForUpdate() // safety in txn
            ->first();

        if (!$balanceRecord) return;

        [$fyStart, $fyEnd] = $this->fiscalYearRange($tenantId, $leave->start_date);

        foreach ($leave->details as $detail) {
            $leaveType  = strtoupper($detail['type']);
            $session   = strtoupper($detail['session']);
            $days      = str_contains($session, 'HALF') ? 0.5 : 1.0;
            $dDate     = Carbon::parse($detail['date']);

            $balanceField = $dDate->between($fyStart, $fyEnd) ? 'balanced_leaves' : 'next_year_balance';

            $arr = $balanceRecord->{$balanceField} ?? [];
            $current = $arr[$leaveType] ?? 0;

            if ($approve) {
                if ($current < $days) {
                    return $this->errorResponse("Insufficient balance for {$leaveType} (need {$days}, have {$current}).", 422);
                }
                $arr[$leaveType] = $current - $days;
            } elseif ($wasPreviouslyApproved === true) {
                $arr[$leaveType] = $current + $days;
            }

            $balanceRecord->{$balanceField} = $arr;
        }

        $balanceRecord->save();
    }

    private function fiscalYearRange(string $tenantId, string $referenceDate): array
    {
        $cfg = TenantConfig::where('tenant_id', $tenantId)->first(['fiscal_year_start_month']);
        $startMonth = (int) ($cfg->fiscal_year_start_month ?? 4); // default April

        $ref = Carbon::parse($referenceDate)->startOfDay();
        $year = $ref->month < $startMonth ? $ref->year - 1 : $ref->year;

        $start = Carbon::create($year, $startMonth, 1)->startOfDay();
        $end   = (clone $start)->addYear()->subDay()->endOfDay();

        return [$start, $end];
    }





    public function balanceLeaves(Request $request)
    {
        $tenantConfig = TenantConfig::where('tenant_id', $request->user()->tenant_id)->first();
        $config = $tenantConfig->config;
        $leaveTypes = collect($config['leave_types'] ?? []);
        $renewalMonth = $tenantConfig->fiscal_year_start_month ?? 4;
        $probationDays = $config['employee_type_rules']['probation_period_days'] ?? 180;
        $noticeDays = $config['employee_type_rules']['notice_period_days'] ?? 90;
        $accrualRules = $config['leave_accrual_rules'] ?? [];

        if ($request->has("userId")) {
            $user = User::with('profile')->where("_id", $request->userId)->first();
        } else {
            $user = $request->user();
        }

        $currentDate = Carbon::now();
        $currentYear = $currentDate->year;
        $currentMonth = $currentDate->month;

        $joiningDate = $this->parseDate($user->profile->joining_date ?? '');
        $confirmationDate = $this->parseDate($user->profile->confirmation_date ?? '')
            ?? ($joiningDate ? $joiningDate->copy()->addDays($probationDays) : null);
        $noticePeriodDate = $this->parseDate($user->profile->notice_period_start_date ?? null);

        $currentEmpStatus = $user->profile->emp_status ?? 'Probation period';
        $probationStatus = false;
        $confirmationStatus = false;
        $noticePeriodStatus = false;

        if ($currentEmpStatus === 'Confirm') {
            if ($confirmationDate && $confirmationDate > $currentDate) {
                $probationStatus = true;
            } else {
                $confirmationStatus = true;
            }
        } elseif ($currentEmpStatus === 'Notice period') {
            if ($noticePeriodDate && $noticePeriodDate > $currentDate) {
                if ($confirmationDate && $confirmationDate > $currentDate) {
                    $probationStatus = true;
                } else {
                    $confirmationStatus = true;
                }
            } else {
                $noticePeriodStatus = true;
            }
        } else {
            $probationStatus = true;
        }
        $currentEmpStatus = $probationStatus ? 'Probation period' : ($confirmationStatus ? 'Confirm' : 'Notice period');
        $nextYearLeaves = [];
        $nextYearBalance = [];
        foreach ($leaveTypes as $leave) {
            $leaveName = $leave['name'];
            $rules = $accrualRules[$currentEmpStatus] ?? ['max_months' => 12, 'multipliers' => []];
            $maxMonths = $rules['max_months'] ??
                ($currentEmpStatus === 'Probation period' ? ceil($probationDays / 30) : ($currentEmpStatus === 'Notice period' ? ceil($noticeDays / 30) : 12));

            $multiplier = $rules['multipliers'][$leaveName] ??
                ($currentEmpStatus === 'Confirm' ? ($leave['max_days'] ?? 0) / 12 : 0);
            $calculated = $this->calculateLeaveAccrual(
                $maxMonths,
                $currentEmpStatus === 'Confirm',
                $currentEmpStatus,
                $multiplier,
                $leave['max_days'] ?? 0,
                $probationDays,
                $noticeDays
            );
            $nextYearLeaves[$leaveName] = $calculated;
            $nextYearBalance[$leaveName] = $calculated;
        }
        $sessionYear = ($currentMonth < $renewalMonth) ? $currentYear - 1 : $currentYear;
        $balance = BalancedLeaves::where("user_id", $user->id)->where('tenant_id', $tenantConfig->tenant_id)
            ->where('emp_status', $currentEmpStatus)
            ->where('session_year', $sessionYear)
            ->first();

        if (!$balance) {
            $leaveAllArr = $this->calculateRemainingLeavesByEmpStatus($user, $tenantConfig);

            $allocatedLeavesArr = $leaveAllArr['allocated_leaves_arr'] ?? $nextYearLeaves;
            $balancedLeavesArr = $leaveAllArr['balanced_leaves_arr'] ?? $nextYearLeaves;

            $balance = BalancedLeaves::create([
                "user_id" => $user->id,
                'tenant_id' => $tenantConfig->tenant_id,
                "emp_status" => $currentEmpStatus,
                "session_year" => $sessionYear,
                'allocated_leaves' => $allocatedLeavesArr,
                'balanced_leaves' => $balancedLeavesArr,
                'next_year_leaves' => $nextYearLeaves,
                'next_year_balance' => $nextYearBalance
            ]);
        }
        return $this->successResponse([
            'balance' => $balance->balanced_leaves ?? [],
            'allocated_leaves' => $balance->allocated_leaves ?? [],
            'next_year' => [
                'balance' => $balance->next_year_balance ?? $nextYearLeaves,
                'allocated_leaves' => $balance->next_year_leaves ?? $nextYearLeaves,
            ],
            'current_emp_status' => $currentEmpStatus,
            'leave_balance_id' => $balance->_id,
            'success' => true
        ]);
    }




    public function departmentWiseLeaveCounts(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $departmentId = $request->input('department_id');
        $startDate = $request->input('start_date')
            ? Carbon::parse($request->input('start_date'))->startOfDay()
            : Carbon::now()->startOfMonth();
        $endDate = $request->input('end_date')
            ? Carbon::parse($request->input('end_date'))->endOfDay()
            : Carbon::now()->endOfMonth();
        // Fetch department
        if ($departmentId && $departmentId !== 'all') {
            $department = Department::where('tenant_id', $tenantId)
                ->where('_id', $departmentId)
                ->with('employees')
                ->first();
            $departmentName = $department->name;

            $departmentLeaveCount = 0;
            if ($department && $department->employees->count() > 0) {
                $userIds = $department->employees->pluck('user_id')->toArray();
                $departmentLeaveCount = Leave::where('tenant_id', $tenantId)
                    ->whereIn('user_id', $userIds)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();
            }
        } else {
            $departmentLeaveCount = Leave::where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->count();
        }

        return $this->successResponse([
            'department_leave_count' => $departmentLeaveCount,
            'department_name' => $departmentName ?? 'All Departments',
        ], 'Department Wise Leave Counts', 200);
    }
    public function getLeaveDashboardStats(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $now = Carbon::now();
        $startOfThisMonth = $now->copy()->startOfMonth();
        // Fetch tenant config
        $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
        $salaryHoldRule = $tenantConfig->config['salary_hold_rule'] ?? [];
        $totalLeaves = Leave::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startOfThisMonth, $now])
            ->count();
        //   if ($user->hasPermission('is_reporter') && $user->role_id != 2) {
        //             $userIds = getUserIdsByReporter($user->_id);
        //             $totalLeaves->whereIn('user_id', $userIds)->orWhere('user_id', $user->id);
        //          }
        //         if ($user->role_id != 2 && !$user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
        //             $totalLeaves->where('user_id', $user->id);
        //         }
        // Pending approvals
        $pendingLeaves = Leave::where('tenant_id', $tenantId)
            ->where('leave_status', 1)
            ->whereBetween('created_at', [$startOfThisMonth, $now])
            ->count();

        // Salary Hold count (if enabled)
        $salaryHoldCount = 0;
        if (!empty($salaryHoldRule['enabled']) && $salaryHoldRule['enabled'] === true) {
            $holdAfterDays = $salaryHoldRule['hold_after_days'] ?? 3;
            $salaryHoldCount = Leave::where('tenant_id', $tenantId)
                ->where('leave_status', 2)
                ->whereBetween('created_at', [$startOfThisMonth, $now])
                ->get()
                ->groupBy('user_id')
                ->filter(function ($leaves) use ($holdAfterDays) {
                    return $leaves->sum('total_days') >= $holdAfterDays;
                })
                ->count();
        }
        return $this->successResponse([
            'total_leave_request' => $totalLeaves,
            'pending_leaves' => $pendingLeaves,
            'salary_hold' => $salaryHoldCount,
        ], 'Leave Dashboard Stats', 200);
    }


    public function getLeaveBalance(Request $request)
    {
        if ($request->has("userId")) {
            $user = User::with('profile')->where("_id", $request->userId)->first();
        } else {
            $user = $request->user();
        }

        if (!$user->hasPermission('apply_leaves')) {
            $this->errorResponse('You do not have permission to apply leaves.', 403);
        }

        $rawEmpStatus = strtolower(trim($user->profile->emp_status ?? ''));
        if ($rawEmpStatus === 'confirmed') {
            $normalizedEmpStatus = 'Confirm';
        } else {
            // Use the original value (first letter capitalized) for known statuses
            $normalizedEmpStatus = ucfirst($rawEmpStatus);
        }
        $joiningDateRaw = $user->profile->joining_date ?? '';
        $joiningDate = ($joiningDateRaw !== 'null' && $joiningDateRaw !== null && $joiningDateRaw !== 'undefined' && $joiningDateRaw !== '')
            ? Carbon::parse($joiningDateRaw)
            : null;

        $confirmationDateRaw = $user->profile->confirmation_date ?? '';
        $confirmationDate = ($confirmationDateRaw !== 'null' && $confirmationDateRaw !== null && $confirmationDateRaw !== 'undefined' && $confirmationDateRaw !== '')
            ? Carbon::parse($confirmationDateRaw)
            : null;

        $noticePeriodDateRaw = $user->profile->notice_period_start_date ?? '';
        $noticePeriodDate = ($noticePeriodDateRaw !== 'null' && $noticePeriodDateRaw !== null && $noticePeriodDateRaw !== 'undefined' && $noticePeriodDateRaw !== '')
            ? Carbon::parse($noticePeriodDateRaw)
            : null;
        if (!$confirmationDate && $joiningDate) {
            $confirmationDate = $joiningDate->copy()->addMonths(6);
        }

        $probationStatus = false;
        $confirmationStatus = false;
        $noticePeriodStatus = false;

        if ($normalizedEmpStatus === 'Confirm') {
            if ($confirmationDate && $confirmationDate->isFuture()) {
                $probationStatus = true;
            } else {
                $confirmationStatus = true;
            }
        } elseif ($normalizedEmpStatus === 'Notice period') {
            if ($noticePeriodDate && $noticePeriodDate->isFuture()) {
                if ($confirmationDate) {
                    if ($confirmationDate->isFuture()) {
                        $probationStatus = true;
                    } else {
                        $confirmationStatus = true;
                    }
                } else {
                    $probationStatus = true;
                }
            } else {
                $noticePeriodStatus = true;
            }
        } else {
            $probationStatus = true;
        }

        $currentEmpStatus = $probationStatus
            ? 'Probation period'
            : ($confirmationStatus ? 'Confirm' : ($noticePeriodStatus ? 'Notice period' : ''));

        // Fetch the tenant configuration to retrieve leave types as well.
        $tenantConfig = TenantConfig::where('tenant_id', $user->tenant_id)->first();
        $leaveTypes = [];
        if ($tenantConfig && isset($tenantConfig->config['leave_types'])) {
            $leaveTypes = $tenantConfig->config['leave_types'];
        }
        // Ensure LWP is always included.
        $foundLWP = false;
        foreach ($leaveTypes as $lt) {
            if (strtoupper($lt['name']) === 'LWP') {
                $foundLWP = true;
                break;
            }
        }
        if (!$foundLWP) {
            $leaveTypes[] = ['name' => 'LWP', 'max_days' => 90];
        }

        // Build an array of allowed leave type codes (uppercase)
        $allowedTypes = [];
        foreach ($leaveTypes as $lt) {
            $allowedTypes[] = strtoupper($lt['name']);
        }

        // Retrieve the leave balance record for the current employment status.
        $leaveBalance = BalancedLeaves::where('user_id', $user->_id)
            ->where('tenant_id', $user->tenant_id)
            ->where('emp_status', $currentEmpStatus)
            ->first();

        // Filter the balanced and allocated leaves so that only leave types from allowedTypes are returned.
        if ($leaveBalance) {
            $filterArray = function ($data) use ($allowedTypes) {
                $filtered = [];
                if (is_array($data)) {
                    foreach ($data as $key => $value) {
                        if (in_array(strtoupper($key), $allowedTypes)) {
                            $filtered[strtoupper($key)] = $value;
                        }
                    }
                }
                return $filtered;
            };

            $balanced = $filterArray($leaveBalance->balanced_leaves);
            $allocated = $filterArray($leaveBalance->allocated_leaves);
            $nextBalance = $filterArray($leaveBalance->next_year_balance);
            $nextAllocated = $filterArray($leaveBalance->next_year_leaves);

            return $this->successResponse([
                'success' => true,
                'current_year_balance' => $balanced,
                'current_year_allocated_leaves' => $allocated,
                'next_year_balance' => $nextBalance,
                'next_year_allocated_leaves' => $nextAllocated,
                'leave_types' => $leaveTypes
            ]);
        }
    }


    public function updateLeaveApproval(Request $request, $id)
    {
        try {
            // Validate required approval params
            $request->validate([
                'leave_reply' => 'nullable|max:2500000',
                'action' => 'nullable|in:approve,reject',
            ]);

            // Fetch leave request with its applicant
            $leave = Leave::where('_id', $id)->with('user')->first();
            if (!$leave) {
                return $this->errorResponse("Leave request not found.", 404);
            }

            $currentUser = $request->user();

            // Prevent self-approval of one's own leave
            if ($currentUser->id == $leave->user_id) {
                return $this->errorResponse("You cannot approve your own leave request.", 403);
            }

            $action = $request->input('action');

            // Modified guard: Approval updates allowed only if current status is pending (1) or under review (5)
            // Rejection updates allowed if the leave is pending (1), under review (5) or even already approved (2)
            if ($action === 'approve' && !in_array($leave->leave_status, [1, 5])) {
                return $this->errorResponse("Only pending or under review leave requests can be approved.", 422);
            }
            if ($action === 'reject' && !in_array($leave->leave_status, [1, 2, 5])) {
                return $this->errorResponse("Only pending, approved or under review leave requests can be rejected.", 422);
            }

            // Check approval permissions
            $canApproveLevel1 = $currentUser->hasPermission('leave_level_1_approval');
            $canApproveLevel2 = $currentUser->hasPermission('leave_level_2_approval');
            if (!$canApproveLevel1 && !$canApproveLevel2) {
                return $this->errorResponse("You are not authorized to approve or reject leave requests.", 403);
            }

            // Load tenant configuration and check if two-level leave approval is enabled
            $tenantConfig = TenantConfig::where('tenant_id', $currentUser->tenant_id)->first();
            $isTwoLevelApprovalEnabled = $tenantConfig->config['two_level_approval'] ?? false;

            // Initialize variables from the leave record
            $approvedBy = $leave->approved_by ?? [];
            $rejectedBy = $leave->rejected_by ?? [];
            $newStatus = $leave->leave_status; // 1: Pending, 2: Approved, 4: Rejected, 5: Pending Level2 approval

            // Store original status for later restoration
            $oldStatus = $leave->leave_status;

            // 🔹 Auto-determine approval level based on user permissions
            if ($canApproveLevel2) {
                $approvalLevel = 2;
            } elseif ($canApproveLevel1) {
                $approvalLevel = 1;
            } else {
                return $this->errorResponse("Unable to determine approval level.", 403);
            }


            if ($action === 'approve') {
                if ($isTwoLevelApprovalEnabled) {
                    // Two-level approval: Level1 approval makes it pending (status 5)
                    if ($approvalLevel == 1) {
                        if (isset($leave->level1_approved) && $leave->level1_approved) {
                            return $this->errorResponse("Level 1 approval has already been done. Awaiting Level 2 decision.", 400);
                        }
                        if (!$canApproveLevel1) {
                            return $this->errorResponse("You are not authorized for Level 1 approval.", 403);
                        }
                        if (!in_array($currentUser->id, $approvedBy)) {
                            $approvedBy[] = $currentUser->id;
                        }
                        $newStatus = 5;  // Pending Level2 approval
                        $level1Approved = true;
                    } elseif ($approvalLevel == 2) {
                        if (!$canApproveLevel2) {
                            return $this->errorResponse("You are not authorized for Level 2 approval.", 403);
                        }
                        if (!in_array($currentUser->id, $approvedBy)) {
                            $approvedBy[] = $currentUser->id;
                        }
                        // Final approval at Level2
                        $newStatus = 2;
                    }
                } else {
                    // Single-level approval: any approval finalizes the request
                    if (!in_array($currentUser->id, $approvedBy)) {
                        $approvedBy[] = $currentUser->id;
                    }
                    $newStatus = 2;
                }
            } elseif ($action === 'reject') {
                // Rejection is processed as final rejection
                // In two-level approval, only Level2 can reject
                if ($isTwoLevelApprovalEnabled) {
                    if ($approvalLevel == 1) {
                        return $this->errorResponse("In two-level approval mode, only Level 2 approvers can reject the request.", 403);
                    } elseif ($approvalLevel == 2) {
                        if (!$canApproveLevel2) {
                            return $this->errorResponse("You are not authorized for Level 2 rejection.", 403);
                        }
                        if (!in_array($currentUser->id, $rejectedBy)) {
                            $rejectedBy[] = $currentUser->id;
                        }
                        $newStatus = 4;
                    }
                } else {
                    if (($approvalLevel == 1 && !$canApproveLevel1) || ($approvalLevel == 2 && !$canApproveLevel2)) {
                        return $this->errorResponse("You are not authorized to reject at the selected level.", 403);
                    }
                    if (!in_array($currentUser->id, $rejectedBy)) {
                        $rejectedBy[] = $currentUser->id;
                    }
                    $newStatus = 4;
                }
            }

            // Build update payload for the leave record
            $updateData = [
                'approved_by' => array_values(array_unique($approvedBy)),
                'rejected_by' => array_values(array_unique($rejectedBy)),
                'leave_status' => $newStatus,
            ];
            if ($isTwoLevelApprovalEnabled && isset($level1Approved) && $level1Approved) {
                $updateData['level1_approved'] = true;
            }

            // Update the leave record
            $leave->update($updateData);

            // -------------------------
            // Adjust the leave balance accordingly.
            // --- Updated Fiscal Year Logic ---
            // Determine current fiscal year boundaries (fiscal year starts on April 1)
            $fiscalStartMonth = $tenantConfig->fiscal_year_start_month ?? 1; // default Jan if not set

            $currentDate = Carbon::now();
            $currentMonth = $currentDate->month;
            $currentYear = $currentDate->year;

            // If current month >= fiscal start month, fiscal year starts this year
            if ($currentMonth >= $fiscalStartMonth) {
                $currentFiscalYearStart = Carbon::create($currentYear, $fiscalStartMonth, 1)->startOfDay();
                $currentFiscalYearEnd = Carbon::create($currentYear + 1, $fiscalStartMonth, 1)
                    ->subDay()
                    ->endOfDay();
            } else {
                // Otherwise fiscal year started last year
                $currentFiscalYearStart = Carbon::create($currentYear - 1, $fiscalStartMonth, 1)->startOfDay();
                $currentFiscalYearEnd = Carbon::create($currentYear, $fiscalStartMonth, 1)
                    ->subDay()
                    ->endOfDay();
            }

            // Get the user's BalancedLeaves record.
            $balanceRecord = BalancedLeaves::where('user_id', $leave->user_id)
                ->where('tenant_id', $currentUser->tenant_id)
                ->first();

            // If leave is approved or rejected (after being approved), adjust the leave balance.
            if (($newStatus == 2 || ($newStatus == 4 && $oldStatus == 2)) && $balanceRecord) {
                foreach ($leave->details as $detail) {
                    $leaveType = strtoupper($detail['type']);
                    $session = strtoupper($detail['session']);
                    $requestedLeaveDays = (strpos($session, 'HALF') !== false) ? 0.5 : 1;
                    $detailDate = Carbon::parse($detail['date']);

                    // Determine which balance field to use
                    if ($detailDate->between($currentFiscalYearStart, $currentFiscalYearEnd)) {
                        $balanceField = 'balanced_leaves';
                    } else {
                        $balanceField = 'next_year_balance';
                    }

                    $balanceArray = $balanceRecord->{$balanceField} ?? [];
                    $currentBalance = isset($balanceArray[$leaveType]) ? $balanceArray[$leaveType] : 0;

                    if ($newStatus == 2) {
                        // Deduction logic for approval
                        if ($currentBalance < $requestedLeaveDays) {
                            return $this->errorResponse("Insufficient balance for {$leaveType} leave (required: {$requestedLeaveDays}, available: {$currentBalance}).", 422);
                        }
                        $balanceArray[$leaveType] = $currentBalance - $requestedLeaveDays;
                    } elseif ($newStatus == 4 && $oldStatus == 2) {
                        // Restoration logic for rejection
                        $balanceArray[$leaveType] = $currentBalance + $requestedLeaveDays;
                    }

                    $balanceRecord->{$balanceField} = $balanceArray;
                }

                // Save the changes to the database after processing all details
                $balanceRecord->save();
            }
            if (!empty($request->leave_reply) && strtolower($request->leave_reply) !== 'null') {
                $leave->comments()->create([
                    'body' => $request->leave_reply,
                    'user_id' => $currentUser->id,
                ]);
            }
            $tenantConfigSetting = TenantConfig::where('tenant_id', $currentUser->tenant_id)->first();
            $email_notification_status = $tenantConfigSetting->email_notification_status ?? 'No';
            $timeoff_mail = $tenantConfigSetting->timeoff_mail ?? '';
            $host = request()->getHost();
            $receiver_email_list = [];
            $receiver_email_list[] = $timeoff_mail ?? '';
            $emailMessage = $request->leave_reply ?? '';

            if ($host == config('constant.host')) {
                $reporters_email_list = getReceiverEmailList($currentUser);
                if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                    foreach ($reporters_email_list as $email) {
                        array_push($receiver_email_list, $email);
                    }
                }
            }
            $receiver_email = array_unique($receiver_email_list) ?? [];

            $sender_email = $currentUser->email ?? '';
            $self_reply = false;
            if ($currentUser->_id == $leave->user->_id) {
                $receiver_email_list[] = $timeoff_mail ?? '';
                $self_reply = true;
                if ($host == config('constant.host')) {
                    $reporters_email_list = getReceiverEmailList($currentUser);
                    if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                        foreach ($reporters_email_list as $email) {
                            array_push($receiver_email_list, $email);
                        }
                    }
                }
                $receiver_email = array_unique($receiver_email_list);
            } else {
                $receiver_email = [$leave->user->email] ?? [];
                $self_reply = false;
            }

            $reporterIds = getReporterIds($currentUser);
            $users  = User::WhereIn("_id", $reporterIds)->get();
            $cc_mails = [];
            foreach ($users as $oneUser) {
                if (!in_array($oneUser->email, $receiver_email)) {
                    array_push($cc_mails, $oneUser->email);
                }
            }

            $notify_type = "Leave Request Reply";
            $notify_type_details_id = $leave->_id;
            $title = $leave->title ?? "Leave Request - " . Carbon::now()->format('d-m-Y H:i:s');
            $info = [
                "first_name" => $currentUser->first_name,
                "last_name"  => $currentUser->last_name,
                "photo"      => $currentUser->profile->photo ?? '',
                "info"       => $title,
                "message"    => $request->leave_reply,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
            ];

            if (count($receiver_email) != 0 && $email_notification_status == 'Yes') {
                $management_user = $currentUser;
                $LeaveData = Leave::where("_id", $id)->with('user')->first();
                $reply_data = array("leave_reply" => $emailMessage);

                // $this->sendLeaveRequestNotificationMail($notify_type,$info,$sender_email,$receiver_email,$LeaveData,$cc_mails,$self_reply,$reply_data,$management_user,$timeoff_mail);
            }

            Notification::send($users, new Notifications($info));
            broadcast(new \App\Events\RealTimeMessageNotification("noti", $notify_type, $notify_type_details_id, now()))->toOthers();

            return $this->successResponse([
                'message' => "Leave approved successfully.",
                'success' => true
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse("An error occurred while approving leave: " . $e->getMessage(), 500, [
                'exception' => $e->getMessage()
            ]);
        }
    }

    public function modifyLeaveDetailsBeforeApprove(Request $request)
    {
        try {
            // Validate required parameters
            $request->validate([
                'modified_details' => 'required|array',
                'action' => 'required|in:approve,reject',
                'leave_reply' => 'nullable|max:2500000',
            ]);
            $leave_id = $request->leave_id ?? '';

            // Fetch leave application
            $leave = Leave::where('_id', $leave_id)->with('user')->first();
            if (!$leave) {
                return $this->errorResponse("Leave request not found.", 404);
            }

            $currentUser = $request->user();

            // Prevent self-approval
            if ($currentUser->id == $leave->user_id) {
                return $this->errorResponse("You cannot approve or modify your own leave request.", 403);
            }

            $action = $request->input('action');

            // Only allow modifying if leave is pending or under review
            if (!in_array($leave->leave_status, [1, 5])) {
                return $this->errorResponse("Only pending or under review leave requests can be modified.", 422);
            }

            // Permission checks (same as update logic)
            $canApproveLevel1 = $currentUser->hasPermission('leave_level_1_approval');
            $canApproveLevel2 = $currentUser->hasPermission('leave_level_2_approval');
            if (!$canApproveLevel1 && !$canApproveLevel2) {
                return $this->errorResponse("You are not authorized to approve or modify leave requests.", 403);
            }

            $tenantConfig = TenantConfig::where('tenant_id', $currentUser->tenant_id)->first();
            $isTwoLevelApprovalEnabled = $tenantConfig->config['two_level_approval'] ?? false;
            $fiscalStartMonth = $tenantConfig->fiscal_year_start_month ?? 4;

            // Determine fiscal year boundaries
            $currentDate = Carbon::now();
            $currentMonth = $currentDate->month;
            $currentYear = $currentDate->year;
            $currentFiscalYearStart = $currentMonth >= $fiscalStartMonth
                ? Carbon::create($currentYear, $fiscalStartMonth, 1)->startOfDay()
                : Carbon::create($currentYear - 1, $fiscalStartMonth, 1)->startOfDay();
            $currentFiscalYearEnd = $currentMonth >= $fiscalStartMonth
                ? Carbon::create($currentYear + 1, $fiscalStartMonth, 1)->subDay()->endOfDay()
                : Carbon::create($currentYear, $fiscalStartMonth, 1)->subDay()->endOfDay();

            // Parse and prepare leave modification details
            $modifiedDetails = $request->input('modified_details', []);
            $totalLeave = [
                'current_year' => [],
                'next_year' => [],
            ];
            $appliedDatesArr = [];

            foreach ($modifiedDetails as $aleave) {
                $leaveDate = Carbon::parse($aleave['date'] ?? $aleave->date);
                $leaveType = strtoupper($aleave['type'] ?? $aleave->type);
                $session = strtoupper($aleave['session'] ?? $aleave->session);
                $leaveDays = (strpos($session, 'HALF') !== false) ? 0.5 : 1;

                if ($leaveDate->between($currentFiscalYearStart, $currentFiscalYearEnd)) {
                    $totalLeave['current_year'][$leaveType] = ($totalLeave['current_year'][$leaveType] ?? 0) + $leaveDays;
                } else {
                    $totalLeave['next_year'][$leaveType] = ($totalLeave['next_year'][$leaveType] ?? 0) + $leaveDays;
                }
                $appliedDatesArr[] = $leaveDate->format('Y-m-d');
            }

            // Balance checks
            $balanceRecord = BalancedLeaves::where('user_id', $leave->user_id)
                ->where('tenant_id', $currentUser->tenant_id)
                ->first();
            if (!$balanceRecord) {
                return $this->errorResponse("Leave balance record not found.", 422);
            }

            foreach ($totalLeave['current_year'] as $type => $days) {
                $currentBalance = isset($balanceRecord->balanced_leaves[$type]) ? $balanceRecord->balanced_leaves[$type] : 0;
                if ($currentBalance < $days) {
                    return $this->errorResponse("Insufficient {$type} balance for current year.", 422);
                }
            }
            foreach ($totalLeave['next_year'] as $type => $days) {
                $nextYearBalance = isset($balanceRecord->next_year_balance[$type]) ? $balanceRecord->next_year_balance[$type] : 0;
                if ($nextYearBalance < $days) {
                    return $this->errorResponse("Insufficient {$type} balance for next fiscal year.", 422);
                }
            }

            // Prevent approving dates already approved elsewhere
            if ($action === 'approve') {
                $approvedDatesList = $this->checkLeaveDateAcceptanceStatus($leave->user_id, $appliedDatesArr, $leave->_id);
                if (count($approvedDatesList) > 0) {
                    $datesList = implode(", ", $approvedDatesList);
                    return $this->errorResponse("Dates {$datesList} already approved. Please reject the previous request before approving.", 409);
                }
            }

            // Update leave details
            $leave->details = $modifiedDetails;
            $leave->modified_status = 1;

            // Approval logic (single or two-level)
            if ($action === 'approve') {
                $approvedBy = $leave->approved_by ?? [];
                if (!in_array($currentUser->id, $approvedBy)) {
                    $approvedBy[] = $currentUser->id;
                }
                $leave->approved_by = $approvedBy;
                if ($isTwoLevelApprovalEnabled) {
                    $approvalLevel = $canApproveLevel2 ? 2 : 1;
                    if ($approvalLevel == 1) {
                        if ($leave->level1_approved ?? false) {
                            return $this->errorResponse("Level 1 already approved; awaiting Level 2 approval.", 400);
                        }
                        $leave->level1_approved = true;
                        $leave->leave_status = 5; // Pending Level2
                    } else {
                        $leave->leave_status = 2; // Fully approved
                    }
                } else {
                    $leave->leave_status = 2;
                }
            } elseif ($action === 'reject') {
                $rejectedBy = $leave->rejected_by ?? [];
                if (!in_array($currentUser->id, $rejectedBy)) {
                    $rejectedBy[] = $currentUser->id;
                }
                $leave->rejected_by = $rejectedBy;
                $leave->leave_status = 4;
            }

            $leave->save();

            if ($leave->leave_status == 2) {
                $balancedLeavesArr = $balanceRecord->balanced_leaves ?? [];
                foreach ($totalLeave['current_year'] as $type => $days) {
                    $balancedLeavesArr[$type] = ($balancedLeavesArr[$type] ?? 0) - $days;
                }
                $balanceRecord->balanced_leaves = $balancedLeavesArr;

                $nextYearBalanceArr = $balanceRecord->next_year_balance ?? [];
                foreach ($totalLeave['next_year'] as $type => $days) {
                    $nextYearBalanceArr[$type] = ($nextYearBalanceArr[$type] ?? 0) - $days;
                }
                $balanceRecord->next_year_balance = $nextYearBalanceArr;

                $balanceRecord->save();
            } elseif ($leave->leave_status == 4 && $leave->getOriginal('leave_status') == 2) {
                $balancedLeavesArr = $balanceRecord->balanced_leaves ?? [];
                foreach ($totalLeave['current_year'] as $type => $days) {
                    $balancedLeavesArr[$type] = ($balancedLeavesArr[$type] ?? 0) + $days;
                }
                $balanceRecord->balanced_leaves = $balancedLeavesArr;

                $nextYearBalanceArr = $balanceRecord->next_year_balance ?? [];
                foreach ($totalLeave['next_year'] as $type => $days) {
                    $nextYearBalanceArr[$type] = ($nextYearBalanceArr[$type] ?? 0) + $days;
                }
                $balanceRecord->next_year_balance = $nextYearBalanceArr;

                $balanceRecord->save();
            }


            // Optionally add comment
            if (!empty($request->leave_reply) && strtolower($request->leave_reply) !== 'null') {
                $leave->comments()->create([
                    'body' => $request->leave_reply,
                    'user_id' => $currentUser->id,
                ]);
            }

            // Notification/send mail logic can be copied from updateLeaveApproval if desired
            if (!empty($request->leave_reply) && strtolower($request->leave_reply) !== 'null') {
                $leave->comments()->create([
                    'body' => $request->leave_reply,
                    'user_id' => $currentUser->id,
                ]);
            }
            $tenantConfigSetting = TenantConfig::where('tenant_id', $currentUser->tenant_id)->first();
            $email_notification_status = $tenantConfigSetting->email_notification_status ?? 'No';
            $timeoff_mail = $tenantConfigSetting->timeoff_mail ?? '';
            $host = request()->getHost();
            $receiver_email_list = [];
            $receiver_email_list[] = $timeoff_mail ?? '';
            $emailMessage = $request->leave_reply ?? '';

            if ($host == config('constant.host')) {
                $reporters_email_list = getReceiverEmailList($currentUser);
                if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                    foreach ($reporters_email_list as $email) {
                        array_push($receiver_email_list, $email);
                    }
                }
            }
            $receiver_email = array_unique($receiver_email_list) ?? [];

            $sender_email = $currentUser->email ?? '';
            $self_reply = false;
            if ($currentUser->_id == $leave->user->_id) {
                $receiver_email_list[] = $timeoff_mail ?? '';
                $self_reply = true;
                if ($host == config('constant.host')) {
                    $reporters_email_list = getReceiverEmailList($currentUser);
                    if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                        foreach ($reporters_email_list as $email) {
                            array_push($receiver_email_list, $email);
                        }
                    }
                }
                $receiver_email = array_unique($receiver_email_list);
            } else {
                $receiver_email = [$leave->user->email] ?? [];
                $self_reply = false;
            }

            $reporterIds = getReporterIds($currentUser);
            $users  = User::WhereIn("_id", $reporterIds)->get();
            $cc_mails = [];
            foreach ($users as $oneUser) {
                if (!in_array($oneUser->email, $receiver_email)) {
                    array_push($cc_mails, $oneUser->email);
                }
            }

            $notify_type = "Leave Request Reply";
            $notify_type_details_id = $leave->_id;
            $title = $leave->title ?? "Leave Request - " . Carbon::now()->format('d-m-Y H:i:s');
            $info = [
                "first_name" => $currentUser->first_name,
                "last_name"  => $currentUser->last_name,
                "photo"      => $currentUser->profile->photo ?? '',
                "info"       => $title,
                "message"    => $request->leave_reply,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
            ];

            if (count($receiver_email) != 0 && $email_notification_status == 'Yes') {
                $management_user = $currentUser;
                $LeaveData = Leave::where("_id", $leave_id)->with('user')->first();
                $reply_data = array("leave_reply" => $emailMessage);

                // $this->sendLeaveRequestNotificationMail($notify_type,$info,$sender_email,$receiver_email,$LeaveData,$cc_mails,$self_reply,$reply_data,$management_user,$timeoff_mail);
            }

            Notification::send($users, new Notifications($info));
            broadcast(new \App\Events\RealTimeMessageNotification("noti", $notify_type, $notify_type_details_id, now()))->toOthers();


            return $this->successResponse([
                'message' => "Leave details modified and approval action processed.",
                'success' => true
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse("Error modifying leave details: " . $e->getMessage(), 500);
        }
    }

    public function leaveSummaryDetails(Request $request)
    {
        if (!$request->user()->hasPermission('view_leave_summary')) {
            return $this->errorResponse("You are not authorized to view leave summary.", 403);
        }

        $user = $request->user();
        $exportStatus = $request->export_status ?? 0;

        if (empty($user->tenant_id)) {
            return $this->errorResponse("Invalid tenant for authenticated user.", 400);
        }

        // ------------------ Tenant Config -------------------
        $tenantConfig = TenantConfig::where('tenant_id', $user->tenant_id)->first();
        if (!$tenantConfig || empty($tenantConfig->config)) {
            return $this->errorResponse("Tenant configuration not found.", 404);
        }

        // Get session hours from tenant config
        $sessionHours = $tenantConfig->config['hours']['session_hours'] ?? '08:00:00';
        $sessionHoursParts = explode(':', $sessionHours);
        $maxSessionHoursTimestamp = ($sessionHoursParts[0] * 3600) + ($sessionHoursParts[1] * 60) + ($sessionHoursParts[2] ?? 0);

        // Get leave types from tenant config
        $leaveTypes = collect($tenantConfig->config['leave_types'] ?? [])
            ->pluck('name')
            ->mapWithKeys(function ($name, $index) {
                return [strtolower($name) => $index + 1];
            });

        // Get weekly offs from tenant config
        $weeklyOffs = $tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];

        // grace period from thresholds.details
        $configDetails = $tenantConfig->config['thresholds']['details'] ?? [];
        $graceMinutes = $configDetails['grace_period'] ?? 15;
        $graceUnit = 'm'; // minutes default
        $gracePeriodInSeconds = $graceUnit === 'h'
            ? $graceMinutes * 3600
            : $graceMinutes * 60;

        // salary hold rule
        $salaryRule = $tenantConfig->config['salary_hold_rule'] ?? [];
        $payableDaysDeductPerLateCount = (!empty($salaryRule) && ($salaryRule['enabled'] ?? false))
            ? ($salaryRule['hold_after_days'] ?? 0)
            : 0;

        // ------------------ Date Parsing --------------------
        if (!$request->filled('date')) {
            return response()->json([
                'message' => 'date required',
                'success' => false,
            ], 422);
        }

        if ($request->has('date') && $request->date && $request->date !== 'undefined') {
            $dateParts = explode("to", $request->date);
            $startDate = trim($dateParts[0]);
            $endDate = isset($dateParts[1]) ? trim($dateParts[1]) : $startDate;

            // Validate date strings format: 'DD-MM-YYYY'
            $dateRegex = '/^\d{2}-\d{2}-\d{4}$/';
            if (!preg_match($dateRegex, $startDate) || !preg_match($dateRegex, $endDate)) {
                return response()->json([
                    'message' => 'date format must be DD-MM-YYYY',
                    'success' => false,
                ], 422);
            }
        } else {
            $startDate = Carbon::now()->startOfMonth()->format('d-m-Y');
            $endDate = Carbon::now()->endOfMonth()->format('d-m-Y');
        }



        $periodDateRange = CarbonPeriod::create($startDate, $endDate);

        $start_date_carbon = Carbon::parse($startDate);
        $end_date_carbon = Carbon::parse($endDate);

        $differenceInDays = $start_date_carbon->diffInDays($end_date_carbon);
        $defaultPayableDays = $differenceInDays + 1;
        $globalDefaultPayableDays = $defaultPayableDays;

        // ------------------ Search Parsing ------------------
        $userId = $request->user_id ?? '';
        $search = trim(preg_replace('/\s\s+/', ' ', $request->search ?? ''));
        $searchArr = $search ? explode(" ", $search) : [];

        $firstName = '';
        $lastName = '';

        if (count($searchArr) > 2) {
            $firstName = $searchArr[0] . ' ' . $searchArr[1];
            for ($i = 2; $i < count($searchArr); $i++) {
                $lastName .= $searchArr[$i] . ' ';
            }
        } elseif (count($searchArr) === 2) {
            $firstName = $searchArr[0];
            $lastName = $searchArr[1];
        } elseif (count($searchArr) === 1) {
            $firstName = $lastName = $searchArr[0];
        }

        $firstName = trim($firstName);
        $lastName = trim($lastName);

        // ------------------ Holidays (per tenant) -----------
        $carbonStartDate = Carbon::parse($startDate)->format("Y-m-d");
        $carbonEndDate = Carbon::parse($endDate)->format("Y-m-d");

        $holidays = Holiday::where('tenant_id', $user->tenant_id)
            ->where('status', true)
            ->get();

        $holidaysCount = 0;
        $holidayArr = [];
        $holidayDateArr = [];

        foreach ($holidays as $holiday) {
            if (
                Carbon::parse($holiday->start_date)->lessThanOrEqualTo(Carbon::parse($carbonEndDate)->addHours(23)->addMinutes(59))
                && Carbon::parse($holiday->end_date)->greaterThanOrEqualTo(Carbon::parse($carbonStartDate))
            ) {
                $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
                foreach ($period as $dateItem) {
                    $holidayArr[] = new DateTime($dateItem->format('Y-m-d'));
                    $holidayDateArr[] = $dateItem->format('Y-m-d');
                    $holidaysCount++;
                }
            }
        }
        Log::info("StartDate: $startDate, EndDate: $endDate, UserID: $userId");
        Log::info("Search: $search");
        Log::info("Authenticated user tenant_id: " . $user->tenant_id);


        // ------------------ Employee Query -----------------
        $employees = User::with('leaveBalance')
            ->withLeaveDateRange($startDate, $endDate)
            ->withAttendanceDateRangeWithoutHoliday($startDate, $endDate, $holidayArr, $holidaysCount)
            ->where("role_id", '!=', 1)
            ->where("tenant_id", $user->tenant_id)
            ->where(function ($query) use ($user, $userId, $request, $firstName, $lastName, $searchArr) {

                // ----- Searching by profile -----
                if ($request->search) {
                    $search = trim(strtolower($request->search));
                    $searchArr = preg_split('/\s+/', $search);

                    $query->whereHas('profile', function ($sub) use ($search, $searchArr) {
                        $sub->where(function ($inner) use ($search, $searchArr) {
                            $inner->where('emp_id', 'like', "{$search}%")
                                ->orWhere('first_name', 'like', "{$search}%")
                                ->orWhere('last_name', 'like', "{$search}%");

                            if (count($searchArr) >= 2) {
                                foreach ($searchArr as $word) {
                                    $inner->orWhere('first_name', 'like', "{$word}%")
                                        ->orWhere('last_name', 'like', "{$word}%");
                                }
                            }
                        });
                    });
                }



                // ----- Permission-based filters -----
                // Has full access:
                if ($userId && $user->hasAllPermissions()) {
                    $query->where("_id", $userId);
                }

                // Reporter access:
                if ($user->hasPermission('is_reporter')) {
                    $userIds = getUserIdsByReporter($user->id);
                    if ($userId && in_array($userId, $userIds)) {
                        $query->where("_id", $userId);
                    } else {
                        $query->whereHas('profile', function ($sub) use ($user) {
                            $sub->where("reporter", $user->id);
                        });
                    }
                }

                // everyone else (no reporter / no full permission) -> show only self
                if (!$user->hasAllPermissions() && !$user->hasPermission('is_reporter')) {
                    $query->where("_id", $user->id);
                }
            })
            ->where("is_active", true)
            ->orderBy("first_name");

        $employees = $exportStatus == 1 ? $employees->get() : $employees->paginate(10);
        $leave_summary = new Collection;
        $result = array();
        $export_count = 0;

        foreach ($employees as $employee) {
            $emp_user_id = $employee->_id ?? '';
            $emp_first_name = $employee->first_name ?? '';
            $emp_last_name = $employee->last_name ?? '';
            $emp_name = $emp_first_name . ' ' . $emp_last_name;
            $emp_id = '';

            $taken_total_leaves = 0;

            $emp_shift_type = '';
            $shift_start_time = '';
            $shift_end_time = '';
            $emp_shift_time = '';

            $emp_current_status = '';
            $emp_profile_pic = '/images/no-profile.png';
            $joining_carbon = null;
            $default_payable_days = $globalDefaultPayableDays;
            $confirmation_date = null;
            $notice_period_date = null;
            $notice_period_end_date = null;

            if (isset($employee->profile)) {
                // compare joining date with date range to get the actual payable days and skiped the ulwp for the days before joining
                $joining_date = $employee->profile->joining_date ?? '';
                $joining_carbon = null;

                if ($joining_date != '') {
                    $joining_carbon = Carbon::parse($joining_date);

                    if ($joining_carbon > $start_date_carbon && $joining_carbon <= $end_date_carbon) {
                        $DeferenceInDays = Carbon::parse($joining_carbon)->diffInDays($end_date_carbon);
                        $default_payable_days = $DeferenceInDays + 1;
                    } elseif ($joining_carbon > $end_date_carbon) {
                        $default_payable_days = 0;
                    } else {
                        $default_payable_days = $globalDefaultPayableDays;
                    }
                } else {
                    $default_payable_days = $globalDefaultPayableDays;
                }

                $emp_profile_pic = $employee->profile->photo ?? '';

                // current employement status check
                $current_date = Carbon::now();

                // joining date calculation
                $joining_date = $employee->profile->joining_date ?? '';
                $joining_date = ($joining_date != 'null' && $joining_date != null && $joining_date != 'undefined' && $joining_date != '') ? $joining_date : '';

                if ($joining_date != '') {
                    $joining_date = Carbon::parse($joining_date);
                }

                // confirmation date calculation
                $confirmation_date = $employee->profile->confirmation_date ?? '';
                $confirmation_date = ($confirmation_date != 'null' && $confirmation_date != null && $confirmation_date != 'undefined' && $confirmation_date != '') ? $confirmation_date : '';

                if ($confirmation_date != '') {
                    $confirmation_date = Carbon::parse($confirmation_date);
                } else {
                    $confirmation_date = $joining_date ? Carbon::parse($joining_date)->addMonth(6) : null;
                }

                // notice period date calculation
                $notice_period_date = $employee->profile->notice_period_start_date ?? '';
                $notice_period_end_date = $employee->profile->notice_period_end_date ?? '';
                $notice_period_date = ($notice_period_date != 'null' && $notice_period_date != null && $notice_period_date != 'undefined' && $notice_period_date != '') ? $notice_period_date : '';
                $notice_period_end_date = ($notice_period_end_date != 'null' && $notice_period_end_date != null && $notice_period_end_date != 'undefined' && $notice_period_end_date != '') ? $notice_period_end_date : '';

                if ($notice_period_date != '') {
                    $notice_period_date = Carbon::parse($notice_period_date);
                }

                if ($notice_period_end_date != '') {
                    $notice_period_end_date = Carbon::parse($notice_period_end_date);
                    $start_date_carbon_temp = Carbon::parse($startDate);
                    $end_date_carbon_temp = Carbon::parse($endDate);

                    if ($employee->profile->emp_status == 'Notice period') {
                        if ($notice_period_end_date < $start_date_carbon_temp) {
                            $default_payable_days = 0;
                        } else if ($notice_period_end_date <= $end_date_carbon_temp) {
                            $DeferenceInDaysEmp = Carbon::parse($start_date_carbon_temp)->diffInDays($notice_period_end_date);
                            $default_payable_days = $DeferenceInDaysEmp + 1;
                        }
                    }
                }

                $probation_status = false;
                $confirmation_status = false;
                $notice_period_status = false;

                if ($employee->profile->emp_status == 'Confirm') {
                    if ($confirmation_date > $current_date) {
                        $probation_status = true;
                    } else {
                        $confirmation_status = true;
                    }
                } else if ($employee->profile->emp_status == 'Notice period') {
                    if ($notice_period_date > $current_date) {
                        if ($confirmation_date != '') {
                            if ($confirmation_date > $current_date) {
                                $probation_status = true;
                            } else {
                                $confirmation_status = true;
                            }
                        } else {
                            $probation_status = true;
                        }
                    } else {
                        $notice_period_status = true;
                    }
                } else {
                    $probation_status = true;
                }

                $emp_current_status = $probation_status ? 'Probation period' : ($confirmation_status ? 'Confirm' : ($notice_period_status ? 'Notice period' : ''));

                if (isset($employee->profile->emp_id)) {
                    $emp_id = $employee->profile->emp_id ?? '';
                }
                if (isset($employee->profile->getShift)) {
                    $emp_shift_type = $employee->profile->getShift->name ?? '';
                }

                if (isset($employee->profile->custom_start_time)) {
                    $shift_start_time = $employee->profile->custom_start_time ?? '';
                }
                if (isset($employee->profile->custom_end_time)) {
                    $shift_end_time = $employee->profile->custom_end_time ?? '';
                }

                if ($shift_start_time != '' && $shift_end_time != '') {
                    $emp_shift_time = $shift_start_time . '-' . $shift_end_time;
                }
            }

            $emp_total_payable_days = 0;

            // Initialize leave variables based on tenant config
            foreach ($leaveTypes as $type => $key) {
                ${"emp_allocated_$type"} = 0;
                ${"emp_balance_$type"} = 0;
                ${"emp_taken_$type"} = 0;
                ${"emp_taken_{$type}_dates"} = [];
            }

            // Additional variables for ULWP (Unpaid Leave Without Pay)
            $emp_taken_ulwp = 0;
            $emp_taken_ulwp_dates = [];

            if (isset($employee->leaveBalance)) {
                foreach ($employee->leaveBalance as $leave_balance_by_type) {
                    if ($emp_current_status == $leave_balance_by_type->emp_status) {
                        if (isset($leave_balance_by_type->allocated_leaves)) {
                            foreach ($leaveTypes as $type => $key) {
                                ${"emp_allocated_$type"} = $leave_balance_by_type->allocated_leaves[$type] ?? 0;
                            }
                        }

                        if (isset($leave_balance_by_type->balanced_leaves)) {
                            foreach ($leaveTypes as $type => $key) {
                                ${"emp_balance_$type"} = $leave_balance_by_type->balanced_leaves[$type] ?? 0;
                            }
                        }
                    }
                }
            }

            $leave_dates_array = [];

            if (isset($employee->leaves)) {
                foreach ($employee->leaves as $each_leave_set) {
                    if (isset($each_leave_set->details)) {
                        foreach ($each_leave_set->details as $each_leave) {
                            $each_leave_type = $each_leave['type'] ?? '';
                            $each_leave_date = $each_leave['date'] ?? '';
                            $each_leave_session = $each_leave['session'] ?? '';

                            $each_leave_date_carbon = Carbon::parse($each_leave_date);

                            if ($start_date_carbon <= $each_leave_date_carbon && $each_leave_date_carbon <= $end_date_carbon) {
                                $leave_duration = $each_leave_session == 'FULL DAY' ? 1 : 0.5;

                                // Handle regular leave types from config
                                if ($leaveTypes->has(strtolower($each_leave_type))) {
                                    $type = strtolower($each_leave_type);
                                    if (!in_array($each_leave_date . '[' . $each_leave_session . ']', ${"emp_taken_{$type}_dates"})) {
                                        ${"emp_taken_$type"} += $leave_duration;
                                        array_push(${"emp_taken_{$type}_dates"}, $each_leave_date . '[' . $each_leave_session . ']');
                                    }
                                }
                                // Handle ULWP separately
                                else if ($each_leave_type == 'ULWP') {
                                    if (!in_array($each_leave_date . '[' . $each_leave_session . ']', $emp_taken_ulwp_dates)) {
                                        $emp_taken_ulwp += $leave_duration;
                                        array_push($emp_taken_ulwp_dates, $each_leave_date . '[' . $each_leave_session . ']');
                                    }
                                }

                                // Add to leave dates array
                                if (!in_array(Carbon::parse($each_leave_date)->format('Y-m-d'), $leave_dates_array)) {
                                    $leave_dates_array[] = Carbon::parse($each_leave_date)->format('Y-m-d');
                                }
                            }
                        }
                    }
                }
            }

            // attendance login dates
            $login_date_arr = [];
            $lateCount = 0;
            $lateDates = [];
            $lateDatesIds = [];
            $lateDatesWithTimes = [];

            $lateConsiderCount = 0;
            $lateConsiderDates = [];
            $lateConsiderDatesIds = [];

            $lateAppliedCount = 0;
            $lateAppliedDates = [];

            $weekendsPresentCount = 0;
            $weekendsPresentDates = [];

            if (isset($employee->attendances)) {
                foreach ($employee->attendances as $each_attendance_set) {
                    $login_date = date('Y-m-d', $each_attendance_set->time);
                    $login_attendance_primary_id = $each_attendance_set->_id ?? '';

                    if ($joining_carbon && $joining_carbon <= Carbon::parse($login_date)) {
                        if (!in_array($login_date, $login_date_arr)) {
                            $carbon_login = Carbon::parse($login_date);

                            // Check if it's a weekend based on tenant config
                            $dayOfWeek = strtolower($carbon_login->format('D'));
                            $IsWeekEnd = in_array($dayOfWeek, $weeklyOffs) ? 'Yes' : 'No';

                            if ($IsWeekEnd == 'Yes') {
                                if ($joining_carbon == Carbon::parse($login_date)) {
                                    $default_payable_days++;
                                    $day_type = '[FULL DAY]';
                                } else {
                                    $res = $this->workSummaryByAttendanceIdFullDayOrNot($each_attendance_set->attendance_id ?? "", $maxSessionHoursTimestamp);
                                    $day_type = '';
                                    if ($res) {
                                        $default_payable_days++;
                                        $day_type = '[FULL DAY]';
                                    } else {
                                        $default_payable_days = $default_payable_days + 0.5;
                                        $day_type = '[HALF DAY]';
                                    }
                                }

                                array_push($weekendsPresentDates, $login_date . $day_type);
                                $weekendsPresentCount += ($day_type == '[FULL DAY]') ? 1 : 0.5;
                            }

                            array_push($login_date_arr, $login_date);

                            $login_date_time = date('h:i A', $each_attendance_set->time);
                            $loginTimeStamp = $each_attendance_set->time;

                            $shiftDetails = $this->getShiftTypeHelper($employee->_id, Carbon::parse($login_date)->format("d-m-Y"));

                            if ($shiftDetails['status'] == true) {
                                $shift_start_time = $shiftDetails['time_slot_start'] ?? '';
                            } else {
                                // fetch the default timeslot and check for late
                                $shift_start_time = $employee->profile->custom_start_time ?? '';
                            }

                            $ShiftInTimeStamp = strtotime(Carbon::parse($login_date)->format("d-m-Y") . ' ' . $shift_start_time . ' ' . 'Asia/kolkata');
                            $isLate = ($loginTimeStamp >= ($ShiftInTimeStamp + $gracePeriodInSeconds)) ? 'Yes' : 'No';

                            if ($isLate == 'Yes' && $joining_carbon < Carbon::parse($login_date)) {
                                if (!in_array($login_date, $lateDates)) {
                                    array_push($lateDates, $login_date);
                                    array_push($lateDatesIds, $login_attendance_primary_id);
                                    array_push($lateDatesWithTimes, $login_date_time);
                                    $lateCount++;
                                }

                                $late_consider_status = $each_attendance_set->late_consider_status ?? 0;

                                if ($late_consider_status == 1) {
                                    if (!in_array($login_date, $lateConsiderDates)) {
                                        array_push($lateConsiderDates, $login_date);
                                        array_push($lateConsiderDatesIds, $login_attendance_primary_id);
                                        $lateConsiderCount++;
                                    }
                                } else {
                                    if (!in_array($login_date, $lateAppliedDates)) {
                                        array_push($lateAppliedDates, $login_date);
                                        $lateAppliedCount++;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // calculateAbsentWithoutLeaveRequest
            $absentWithoutLeaveRequestCount = 0;
            $absentWithoutLeaveRequestDate = [];

            foreach ($periodDateRange as $dateItem) {
                if ($joining_carbon && $joining_carbon <= $dateItem) {
                    $exEmpULWPSklipStatus = false;
                    if ($employee->profile->emp_status == 'Notice period') {
                        if ($notice_period_end_date != '') {
                            if ($dateItem > $notice_period_end_date) {
                                $exEmpULWPSklipStatus = true;
                            }
                        }
                    }

                    $check_duplicate_status = false;

                    // Check if it's a weekend based on tenant config
                    $dayOfWeek = strtolower($dateItem->format('D'));
                    $isWeekEnd = in_array($dayOfWeek, $weeklyOffs);

                    if (
                        !in_array($dateItem->format('Y-m-d'), $holidayDateArr)
                        && !in_array($dateItem->format('Y-m-d'), $leave_dates_array)
                        && !in_array($dateItem->format('Y-m-d'), $login_date_arr)
                        && !$isWeekEnd
                        && $dateItem->format('Y-m-d') != Carbon::now()->format('Y-m-d')
                        && $exEmpULWPSklipStatus == false
                    ) {
                        if ($exportStatus == 1) {
                            if (!in_array($dateItem->format('Y-m-d') . '[FULL DAY]', $emp_taken_ulwp_dates)) {
                                array_push($emp_taken_ulwp_dates, $dateItem->format('Y-m-d') . '[FULL DAY]');
                                $check_duplicate_status = true;
                            }
                        } else {
                            if (!in_array($dateItem->format('Y-m-d') . '[FULL DAY]', $absentWithoutLeaveRequestDate)) {
                                array_push($absentWithoutLeaveRequestDate, $dateItem->format('Y-m-d'));
                                $check_duplicate_status = true;
                            }
                        }

                        if ($check_duplicate_status == true) {
                            $absentWithoutLeaveRequestCount++;
                        }

                        // Check for probation/confirm/notice period to manage ULWP or absentWithoutLeaveRequestDate
                        if (in_array($dateItem->format("N"), [1, 5])) { // Monday or Friday
                            $sat_sun_lwp_status = false;

                            if ($employee->profile->emp_status == 'Notice period') {
                                // check for probation and notice
                                if ($dateItem >= $notice_period_date || $confirmation_date == '') {
                                    $sat_sun_lwp_status = true;
                                } elseif ($confirmation_date != '') {
                                    if ($dateItem < $confirmation_date) {
                                        $sat_sun_lwp_status = true;
                                    }
                                }
                            } else {
                                // check for probation
                                if ($confirmation_date == '') {
                                    $sat_sun_lwp_status = true;
                                } elseif ($confirmation_date != '') {
                                    if ($dateItem < $confirmation_date) {
                                        $sat_sun_lwp_status = true;
                                    }
                                }
                            }

                            if ($sat_sun_lwp_status == true) {
                                if ($dateItem->format("N") == 1) { // Monday
                                    $sat_date = Carbon::parse($dateItem->format('Y-m-d'))->subDays(2)->format('Y-m-d');
                                    $sun_date = Carbon::parse($dateItem->format('Y-m-d'))->subDays(1)->format('Y-m-d');
                                } else { // Friday
                                    $sat_date = Carbon::parse($dateItem->format('Y-m-d'))->addDays(1)->format('Y-m-d');
                                    $sun_date = Carbon::parse($dateItem->format('Y-m-d'))->addDays(2)->format('Y-m-d');
                                }

                                if (!in_array($sat_date . '[FULL DAY]', $emp_taken_lwp_dates)) {
                                    $emp_taken_lwp += 1;
                                    array_push($emp_taken_lwp_dates, $sat_date . '[FULL DAY]');
                                }

                                if (!in_array($sun_date . '[FULL DAY]', $emp_taken_lwp_dates)) {
                                    $emp_taken_lwp += 1;
                                    array_push($emp_taken_lwp_dates, $sun_date . '[FULL DAY]');
                                }

                                // Add to leave date array
                                if (!in_array($dateItem->format('Y-m-d'), $leave_dates_array)) {
                                    $leave_dates_array[] = $dateItem->format('Y-m-d');
                                }
                            }
                        }
                    }
                }
            }

            // Calculate total deducted leave value
            $total_deducted_leave_value = $emp_taken_lwp + $emp_taken_ulwp * 2 + $absentWithoutLeaveRequestCount * 2;
            $emp_total_payable_days = $default_payable_days - $total_deducted_leave_value;
            $deduct_payable_days_for_all_late = 0;

            if ($lateCount > 2) {
                $deduct_payable_days_for_all_late = (int)($lateCount / $payableDaysDeductPerLateCount);
            }

            $considered_payable_days_for_late = 0;

            if ($lateConsiderCount > 2) {
                $considered_payable_days_for_late = (int)($lateConsiderCount / $payableDaysDeductPerLateCount);
            }

            $deduct_payable_days_for_late = 0;

            if ($lateAppliedCount > 2) {
                $deduct_payable_days_for_late = (int)($lateAppliedCount / $payableDaysDeductPerLateCount);
                $emp_total_payable_days = $emp_total_payable_days - $deduct_payable_days_for_late;
            }

            $emp_total_payable_days = $emp_total_payable_days < 0 ? 0 : $emp_total_payable_days;

            // Calculate total taken leaves
            $taken_total_leaves = $total_deducted_leave_value;
            foreach ($leaveTypes as $type => $key) {
                $taken_total_leaves += ${"emp_taken_$type"};
            }

            if ($exportStatus == 1) {
                // For export, convert absentWithoutLeaveRequestDate to ULWP
                $emp_taken_ulwp = $emp_taken_ulwp + $absentWithoutLeaveRequestCount;

                $emp_leave_lwp_ulwp_absent_late_string = $emp_taken_lwp . '(LWP) + ' . ($emp_taken_ulwp) . '*2(ULWP) + ' . $deduct_payable_days_for_late . '(LATE)';
                $emp_taken_lwp_string = ($total_deducted_leave_value + $deduct_payable_days_for_late) . ' = ' . $emp_leave_lwp_ulwp_absent_late_string;

                if ($deduct_payable_days_for_late > 0) {
                    for ($i = 0; $i < count($lateAppliedDates); $i++) {
                        array_push($emp_taken_lwp_dates, $lateAppliedDates[$i] . '[Late]');
                    }
                }

                // Prepare export data
                $exportData = [
                    $emp_name,
                    $emp_id,
                    $emp_shift_type,
                    $emp_shift_time,
                    $emp_total_payable_days == 0 ? '0' : $emp_total_payable_days,
                    $lateAppliedCount == 0 ? '0' : $lateAppliedCount,
                ];

                // Add allocated and balanced leaves for each type
                foreach ($leaveTypes as $type => $key) {
                    $exportData[] = ${"emp_allocated_$type"} == 0 ? '0' : ${"emp_allocated_$type"};
                }

                foreach ($leaveTypes as $type => $key) {
                    $exportData[] = ${"emp_balance_$type"} == 0 ? '0' : ${"emp_balance_$type"};
                }

                // Add taken leaves for each type
                foreach ($leaveTypes as $type => $key) {
                    $exportData[] = ${"emp_taken_$type"} == 0 ? '0' : ${"emp_taken_$type"};
                    $exportData[] = implode(', ', ${"emp_taken_{$type}_dates"});
                }

                // Add LWP and ULWP
                $exportData[] = $emp_taken_lwp_string;
                $exportData[] = implode(', ', $emp_taken_lwp_dates);
                $exportData[] = $emp_taken_ulwp == 0 ? '0' : $emp_taken_ulwp;
                $exportData[] = implode(', ', $emp_taken_ulwp_dates);

                $result[$export_count++] = $exportData;
            } else {
                // Prepare data for non-export
                $leaveData = [
                    "user_id" => $emp_user_id,
                    "first_name" => $emp_first_name,
                    "last_name" => $emp_last_name,
                    "full_name" => $emp_name,
                    "photo" => $emp_profile_pic,
                    "emp_id" => $emp_id,
                    "shift_type" => $emp_shift_type,
                    "shift_time" => $emp_shift_time,
                    "total_payable_days" => $emp_total_payable_days,
                    "total_weekends_payable_days" => $weekendsPresentCount ?? 0,
                    "total_weekends_payable_dates" => $weekendsPresentDates ?? [],
                    "total_weekends_payable_days_implode" => implode(', ', $weekendsPresentDates),
                ];

                // Add allocated leaves
                foreach ($leaveTypes as $type => $key) {
                    $leaveData["allocated_$type"] = ${"emp_allocated_$type"};
                }

                // Add balanced leaves
                foreach ($leaveTypes as $type => $key) {
                    $leaveData["balance_$type"] = ${"emp_balance_$type"};
                }

                // Add taken leaves
                foreach ($leaveTypes as $type => $key) {
                    $leaveData["taken_$type"] = ${"emp_taken_$type"};
                    $leaveData["taken_{$type}_dates"] = ${"emp_taken_{$type}_dates"};
                    $leaveData["taken_{$type}_dates_implode"] = implode(', ', ${"emp_taken_{$type}_dates"});
                }

                // Add ULWP
                $leaveData["taken_ulwp"] = $emp_taken_ulwp;
                $leaveData["taken_ulwp_dates"] = $emp_taken_ulwp_dates;
                $leaveData["taken_ulwp_dates_implode"] = implode(', ', $emp_taken_ulwp_dates);

                // Add other data
                $leaveData = array_merge($leaveData, [
                    "taken_total_leaves" => $taken_total_leaves,
                    "taken_leaves_count_without_request" => $absentWithoutLeaveRequestCount,
                    "taken_leaves_dates_without_request" => $absentWithoutLeaveRequestDate,
                    "taken_leaves_dates_without_request_implode" => implode(', ', $absentWithoutLeaveRequestDate),
                    "total_late_count" => $lateCount,
                    "total_late_dates" => $lateDates,
                    "total_late_dates_implode" => implode(', ', $lateDates),
                    "total_deducted_payable_days_for_all_late" => $deduct_payable_days_for_all_late,
                    "all_late_dates_ids" => $lateDatesIds,
                    "all_late_dates_time" => $lateDatesWithTimes,
                    "total_applied_late_count" => $lateAppliedCount,
                    "total_applied_late_dates" => $lateAppliedDates,
                    "total_applied_late_dates_implode" => implode(', ', $lateAppliedDates),
                    "total_deducted_payable_days_for_late" => $deduct_payable_days_for_late,
                    "total_late_consider_count" => $lateConsiderCount,
                    "total_late_consider_dates" => $lateConsiderDates,
                    "total_late_consider_dates_implode" => implode(', ', $lateConsiderDates),
                    "total_consider_payable_days_for_late" => $considered_payable_days_for_late,
                    "all_late_consider_dates_ids" => $lateConsiderDatesIds,
                ]);

                $leave_summary->push($leaveData);
            }
        }

        // Return appropriate response based on export status
        if ($exportStatus == 1) {
            // Export logic here
            $headers = [
                'Employee Name',
                'Employee ID',
                'Shift Type',
                'Shift Time',
                'Total Payable Days',
                'Late Count',
            ];

            // Add headers for allocated and balanced leaves
            foreach ($leaveTypes as $type => $key) {
                $headers[] = "Allocated " . strtoupper($type);
            }

            foreach ($leaveTypes as $type => $key) {
                $headers[] = "Balance " . strtoupper($type);
            }

            // Add headers for taken leaves
            foreach ($leaveTypes as $type => $key) {
                $headers[] = "Taken " . strtoupper($type);
                $headers[] = strtoupper($type) . " Dates";
            }

            // Add LWP and ULWP headers
            $headers[] = "LWP Details";
            $headers[] = "LWP Dates";
            $headers[] = "ULWP";
            $headers[] = "ULWP Dates";

            // Return CSV or other export format
            return response()->json([
                'data' => $result,
                'headers' => $headers,
                'success' => true,
            ]);
        } else {
            return response()->json([
                'data' => $leave_summary,
                'pagination' => [
                    'current_page' => $employees->currentPage(),
                    'last_page' => $employees->lastPage(),
                    'per_page' => $employees->perPage(),
                    'total' => $employees->total(),
                ],
                'success' => true,
            ]);
        }
    }
}
