<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\Tenant;
use App\Models\Holiday;
use App\Models\Employee;
use App\Models\Settings;
use Carbon\CarbonPeriod;
use App\Models\LeaveType;
use App\Models\Department;
use App\Traits\LeaveHelper;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Models\ShiftChangeRequest;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use App\Events\RealTimeMessageNotification;
use Illuminate\Support\Facades\Notification;
use App\Notifications\LeaveReplyNotification;

class ShiftController extends Controller
{
    use LeaveHelper;
    public function getAllShiftChangeRequests(Request $request)
    {
        try {
            $user = $request->user();
            if(!$user->hasPermission('view_shift_change_requests')) {
                return $this->errorResponse('Unauthorized: You do not have permission to view shift change requests.', 403);
            }
            $per_page = $request->per_page ?? 10;
            $search = trim(preg_replace('/\s+/', ' ', $request->search ?? ''));
            $status = [1, 2, 4];

            // Status filter
            if ($request->filled('filterShift')) {
                $status = array_map('intval', json_decode($request->filterShift));
                if (in_array(0, $status)) {
                    $status = [1, 2, 4];
                }
            }

            $query = ShiftChangeRequest::with([
                'user:_id,first_name,last_name,email,department_id',
                'user.profile:user_id,photo,department_id,designation,custom_start_time,custom_end_time,reporter',
                'user.profile.department:_id,name',
                'user.profile.getDesignation:designation_id,name',
                'status:lsid,name'
            ])->where('tenant_id', $user->tenant_id)->whereIn('leave_status', $status)->when($request->filled('reason_category'), function ($q) use ($request) {
                $q->where('reason_category', $request->reason_category);
            });

            if ($user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                $userIds = getUserIdsByReporter($user->_id);
                $query->whereIn('user_id', $userIds)->orWhere('user_id', $user->id);
            }
            if (!$user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                $query->where('user_id', $user->id);
            }

            // Search + department filter like leave index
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
            // Date range filter
            if ($request->filled('date')) {
                $dates = explode('to', $request->date);
                $startDate = Carbon::parse(trim($dates[0]))->startOfDay()->toDateString();
                $endDate = isset($dates[1]) ? Carbon::parse(trim($dates[1]))->endOfDay()->toDateString() : $startDate;
                $query->where(function ($q) use ($startDate, $endDate) {
                    $q->where('details.date', '>=', $startDate);
                    $q->where('details.date', '<=', $endDate);
                });
            }
            $results = $query->latest()->paginate($per_page);
            $allApprovedByIds = collect($results->items())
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

            // Transform data
            $results->getCollection()->transform(function ($shiftRequest) use ($approvedUsers) {
                $approvedByUsers = collect($shiftRequest->approved_by)->map(function ($id) use ($approvedUsers) {
                    $approvedUser = $approvedUsers->get($id);
                    return [
                        'id' => $approvedUser->_id,
                        'name' => $approvedUser->first_name . ' ' . $approvedUser->last_name,
                        'role' => $approvedUser->role->name ?? 'N/A'
                    ];
                })->values();

                return [
                    '_id' => $shiftRequest->_id,
                    'name' => ($shiftRequest->user->first_name ?? '') . ' ' . ($shiftRequest->user->last_name ?? ''),
                    'designation' => $shiftRequest->user->profile->getDesignation->name ?? '',
                    'image' => $shiftRequest->user->profile->photo ?? '',
                    'department' => $shiftRequest->user->profile->department->name ?? '',
                    'shift_change_reason' => strip_tags($shiftRequest->summary ?? ''),
                    'from_date' => Carbon::parse($shiftRequest->start_date)->format('d-m-Y'),
                    'to_date' => Carbon::parse($shiftRequest->end_date)->format('d-m-Y'),
                    'current_shift' => $shiftRequest->user->profile->custom_start_time . ' to ' . $shiftRequest->user->profile->custom_end_time,
                    'new_shift' => $shiftRequest->shift_start_time . ' to ' . $shiftRequest->shift_end_time,
                    'duration_days' => Carbon::parse($shiftRequest->start_date)->diffInDays(Carbon::parse($shiftRequest->end_date)) + 1,
                    'leave_status' => $shiftRequest->status->name ?? 'Unknown',
                    'title' => $shiftRequest->title,
                    'approved_by' => $approvedByUsers,
                ];
            });
            $shiftRequests = pagination($results);
            return $this->successResponse($shiftRequests, 'Shift Change Request List', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while fetching shift change requests', 500);
        }
    }

    public function getShiftChangeStats()
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id ?? null;
        $now = Carbon::now();
        $startOfThisMonth = $now->copy()->startOfMonth();

        // Fetch shift change stats for the user
        $shiftChangeStats = ShiftChangeRequest::where('tenant_id', $tenantId)->whereBetween('created_at', [$startOfThisMonth, $now])->get();

        $totalRequest = $shiftChangeStats->count();
        $approvedRequest = $shiftChangeStats->where('leave_status', 2)->count();
        $pendingRequest = $shiftChangeStats->where('leave_status', 1)->count();

        return $this->successResponse([
            'total_requests' => $totalRequest,
            'approved_requests' => $approvedRequest,
            'pending_requests' => $pendingRequest
        ], 'Shift Change Stats', 200);
    }

    public function getDepartmentWiseShiftChangeStats(Request $request)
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
                $departmentLeaveCount = ShiftChangeRequest::where('tenant_id', $tenantId)
                    ->whereIn('user_id', $userIds)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();
            }
        } else {
            $departmentLeaveCount = ShiftChangeRequest::where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->count();
        }

        return $this->successResponse([
            'department_leave_count' => $departmentLeaveCount,
            'department_name' => $departmentName ?? 'All Departments',
        ], 'Department Wise shift Counts', 200);
    }


    public function store(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id ?? null;

        if ($request->has('details') && is_string($request->details)) {
            $decoded = json_decode($request->details, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $request->merge(['details' => $decoded]);
            } else {
                return $this->errorResponse('Invalid details JSON format.', 422);
            }
        }

        // Permission check
        if (!$user->hasPermission('apply_shifts')) {
            return response()->json([
                'message' => 'Unauthorized: You do not have permission to apply shift changes.',
                'success' => false
            ], 403);
        }

        // Validation
        $request->validate([
            'reason'           => 'required|max:2500000',
            'reason_category'  => 'required',
            'shift_start_time' => 'required',
            'shift_end_time'   => 'required',
            'details'          => 'required|array',
            'details.*.date'   => 'required|date',
        ]);

        $details = $request->details ?? [];
        if (!is_array($details)) {
            return $this->errorResponse('Invalid details format. Expected an array.', 422);
        }

        $shift_details = is_string($request->details) ? json_decode($request->details, true) : $request->details;
        $leaveTypeSubmitted = strtolower($request->leaveType ?? '');
        $numShiftDetails = count($shift_details);

        $uniqueDates = array_unique(array_map(function ($item) {
            return Carbon::parse($item['date'])->format('Y-m-d');
        }, $shift_details));

        $total_days = count($uniqueDates);
        $numUniqueDates = count($uniqueDates);

        if ($leaveTypeSubmitted === 'oneday' && ($numShiftDetails !== 1 || $numUniqueDates !== 1)) {
            return $this->errorResponse("Oneday shift change should contain exactly one date in details.", 422);
        }
        if ($leaveTypeSubmitted === 'moreday' && ($numShiftDetails < 2 || $numUniqueDates < 2)) {
            return $this->errorResponse("Moreday shift change should contain two or more different dates in details.", 422);
        }

        $applied_dates_arr = [];
        foreach ($shift_details as $item) {
            $date = Carbon::parse($item['date']);
            $applied_dates_arr[] = $date->format('Y-m-d');
        }

        $ShiftappliedDates = $this->checkPendingOrApprovedShiftChanges($user->id, $applied_dates_arr, $tenantId, null);
        if (!empty($ShiftappliedDates)) {
            $datesStr = implode(', ', $ShiftappliedDates);
            return $this->errorResponse("You already have leave applied on these dates: {$datesStr}", 422);
        }

        // Calculate date range
        $dates = array_map(fn($detail) => Carbon::parse($detail['date']), $details);
        $startDate = collect($dates)->min()->format('Y-m-d');
        $endDate   = collect($dates)->max()->format('Y-m-d');

        try {
            $fromDate = Carbon::parse($startDate);
            $toDate   = Carbon::parse($endDate);
        } catch (\Exception $e) {
            return $this->errorResponse('Invalid fromDate or toDate format.', 422);
        }

        $currentYear = Carbon::now()->year;
        if ($fromDate->year > $currentYear || $toDate->year > $currentYear) {
            return $this->errorResponse('Shift change requests for next year are not allowed. Please select dates within the current year.', 422);
        }

        foreach ($details as $detail) {
            $date = Carbon::parse($detail['date']);
            if ($date->year > $currentYear) {
                return $this->successResponse([], 'Shift change requests for dates beyond this year are not allowed. Please select dates within the current year.', 422);
            }
        }

        // Fetch tenant with config + holidays
        $tenant = Tenant::with(['tenantConfig', 'holidays' => function ($query) {
            $query->where('status', true);
        }])
            ->where('_id', $tenantId)
            ->first();

        if (!$tenant || !$tenant->tenantConfig) {
            return $this->errorResponse('Tenant config not found.', 404);
        }

        $weeklyOffs = $tenant->tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];
        $weeklyOffsMap = [
            'sun' => 0,
            'mon' => 1,
            'tue' => 2,
            'wed' => 3,
            'thu' => 4,
            'fri' => 5,
            'sat' => 6,
        ];

        $weeklyOffDays = array_map(fn($day) => $weeklyOffsMap[strtolower($day)] ?? null, $weeklyOffs);

        // Collect holiday dates
        $holiday_dates = [];

        $holidays = $tenant->holidays instanceof \Illuminate\Support\Collection
            ? $tenant->holidays
            : collect([$tenant->holidays])->filter();

        foreach ($holidays as $holiday) {
            if (!$holiday->start_date || !$holiday->end_date) continue;

            $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
            foreach ($period as $dateItem) {
                $holiday_dates[] = $dateItem->format('Y-m-d');
            }
        }


        $holidayInvalidDates = [];
        $weekendInvalidDates = [];

        foreach ($details as $detail) {
            $dateStr = $detail['date'] ?? null;
            if (!$dateStr) continue;

            try {
                $date = Carbon::parse($dateStr);
            } catch (\Exception $e) {
                return $this->errorResponse("Invalid date format in details: $dateStr", 422);
            }

            if (in_array($date->format('Y-m-d'), $holiday_dates)) {
                $holidayInvalidDates[] = $date->format('Y-m-d');
                continue;
            }
            if (in_array($date->dayOfWeek, $weeklyOffDays)) {
                $weekendInvalidDates[] = $date->format('Y-m-d');
            }
        }

        if (!empty($holidayInvalidDates)) {
            return $this->errorResponse(
                'Remove holidays from the selected dates: ' . implode(', ', $holidayInvalidDates),
                422
            );
        }
        if (!empty($weekendInvalidDates)) {
            return $this->errorResponse(
                'Please remove weekend days (' . implode(', ', $weekendInvalidDates) . ') from the selected working dates!',
                422
            );
        }

        // Upload files if any
        $uploadedFiles = [];
        if ($request->hasFile('updateFiles')) {
            foreach ($request->file('updateFiles') as $file) {
                $uploadedFiles[] = '/storage/' . $file->storeAs(
                    'ShiftChange',
                    uniqid() . '.' . $file->getClientOriginalExtension(),
                    'public'
                );
            }
        }

        // Create Shift Change request
        $shiftChangeRequest = ShiftChangeRequest::create([
            'user_id'            => $user->id,
            'tenant_id'          => $tenantId,
            'summary'            => $request->reason,
            'reason_category'    => $request->reason_category,
            'title'              => "Shift Change Request - " . Carbon::now()->format('d-m-Y H:i:s'),
            'start_date'         => $startDate,
            'end_date'           => $endDate,
            'total_days'         => $total_days,
            'details'            => $details,
            'leave_status'       => 1,
            'approved_by'        => [],
            'files'              => $uploadedFiles,
            'shift_start_time'   => $request->shift_start_time,
            'shift_end_time'     => $request->shift_end_time,
            'leaveTypeSubmitted' => $leaveTypeSubmitted
        ]);

        // Notifications
        $tenantConfig = $tenant->tenantConfig;
        $email_notification_status = $tenantConfig->email_notification_status ?? 'No';
        $timeoff_mail = $tenantConfig->timeoff_mail ?? '';
        $host = request()->getHost();
        $receiver_email_list = [];
        $receiver_email_list[] = $timeoff_mail ?? '';


        $notify_type = "ShiftChangeRequest";
        $title = $shiftChangeRequest->title;
        $notify_type_details_id = $shiftChangeRequest->_id;
        $info = [
            "first_name" => $user->first_name,
            "last_name"  => $user->last_name,
            "photo"      => $user->profile->photo ?? '',
            "info"       => $title,
            "notify_type" => $notify_type,
            "notify_type_details_id" => $notify_type_details_id,
            "tenant_id" => $tenantId
        ];

        try {

            $reporterIds = getReporterIds($user);
            $usersAsReporters = User::whereIn('_id', $reporterIds)->get();
            $superiorUsers = User::admins()->get();
            $users = $usersAsReporters->merge($superiorUsers);
            $sender_email = $user->email ?? '';
            $host = request()->getHost();
            $receiver_email_list = [$timeoff_mail];

            if (
                $host == config('constant.host')
            ) {
                $reportersEmails = getReceiverEmailList($user);
                if (!empty($reportersEmails)) {
                    $receiver_email_list = array_merge($receiver_email_list, $reportersEmails);
                }
            }

            $receiver_email_list = array_unique(array_filter($receiver_email_list));
            $cc_mails = $users
                ->pluck('email')
                ->diff($receiver_email_list)
                ->toArray();

            if (!empty($sender_email) && !empty($receiver_email_list) && $email_notification_status === 'Yes') {
                $shiftChangeData = ShiftChangeRequest::where('_id', $shiftChangeRequest->_id)->with('user')->first();

                $this->sendShiftChangeRequestNotificationMail(
                    $notify_type,
                    $info,
                    $sender_email,
                    $receiver_email_list,
                    $shiftChangeData,
                    $cc_mails,
                    false,
                    null,
                    null,
                    $timeoff_mail
                );
            }
        } catch (\Throwable $e) {
            // Log error but don't block request
        }

        if ($shiftChangeRequest) {
            Notification::send($users, new Notifications($info));
            return $this->successResponse([], 'Shift Change Request applied successfully', 201);
        }

        return $this->errorResponse('Failed to create shift change request', 500);
    }


    public function updateShiftStatus(Request $request, $id)
    {

        $user = $request->user();
        $validated = $request->validate([
            'shift_change_reply' => 'nullable|string|max:5000',
            'status' => 'nullable|integer|in:1,2,4',
        ]);

        $shiftChangeRequest = ShiftChangeRequest::with('user')
            ->where('_id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->firstOrFail();

        if ($request->filled('status') && $user->_id === $shiftChangeRequest->user_id) {
            return $this->errorResponse("You are not allowed to update your own request.", 403);
        }
        if ($request->filled('status') && !$user->hasAnyPermission([
            'shift_level_1_approval',
            'shift_level_2_approval',
            'reject_shifts'
        ])) {
            return $this->errorResponse("You are not allowed to update this request.", 403);
        }

        if (!empty($request->shift_change_reply) && strtolower($request->shift_change_reply) !== 'null') {
            $shiftChangeRequest->comments()->create([
                'body' => $request->shift_change_reply,
                'user_id' => $user->id,
            ]);
        }
        //lEVEL 1 APPROVAL
        if ($user->hasPermission('shift_level_1_approval') && !$user->hasPermission('shift_level_2_approval')) {
            $shiftChangeRequest->push('approved_by', $user->_id, true);
            $shiftChangeRequest->update([
                'isLevel1Approved' => true
            ]);
        }

        $emailMessage = $request->shift_change_reply;
        if ($request->filled('status') && ($user->hasPermission('shift_level_2_approval') || $user->hasPermission('reject_shifts'))) {
            $shiftChangeRequest->update(['leave_status' => (int) $request->status]);
            $shiftChangeRequest->push('approved_by', $user->_id, true);

            if ($request->status == 2) {
                $emailMessage = "Your shift change request has been Approved.";
                $employee = Employee::where('user_id', $shiftChangeRequest->user_id)
                    ->where('tenant_id', $user->tenant_id)
                    ->first();

                if ($employee) {
                    $employee->update([
                        'old_start_time' => $employee->custom_start_time,
                        'old_end_time'   => $employee->custom_end_time,
                        'custom_start_time' => $shiftChangeRequest->shift_start_time,
                        'custom_end_time'   => $shiftChangeRequest->shift_end_time,
                    ]);
                }
            } else {
                $emailMessage = "Your shift change request has been Rejected.";
            }
        }
        $tenantConfigSetting = TenantConfig::where('tenant_id', $user->tenant_id)->first();
        $email_notification_status = $tenantConfigSetting->email_notification_status ?? 'No';
        $timeoff_mail = $tenantConfigSetting->timeoff_mail ?? '';
        $host = request()->getHost();
        $receiver_email_list = [];
        $receiver_email_list[] = $timeoff_mail ?? '';

        if ($host == config('constant.host')) {
            $user = $request->user();
            $reporters_email_list = getReceiverEmailList($user);
            if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                foreach ($reporters_email_list as $email) {
                    array_push($receiver_email_list, $email);
                }
            }
        }
        $receiver_email =  array_unique($receiver_email_list) ?? [];


        $sender_email = $request->user()->email ?? '';
        $self_reply = false;
        if ($user->_id == $shiftChangeRequest->user->_id) {
            $receiver_email_list[] = $timeoff_mail ?? '';
            $self_reply = true;
            if ($host == config('constant.host')) {
                $reporters_email_list = getReceiverEmailList($user);
                if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                    foreach ($reporters_email_list as $email) {
                        array_push($receiver_email_list, $email);
                    }
                }
            }
            $receiver_email = array_unique($receiver_email_list);
        } else {
            $receiver_email = [$shiftChangeRequest->user->email] ?? [];
            $self_reply = false;
        }
        $reporterIds = getReporterIds($request->user());
        $users  = User::WhereIn("_id", $reporterIds)->get();
        $cc_mails = [];
        foreach ($users as $oneUser) {
            if (!in_array($oneUser->email, $receiver_email)) {
                array_push($cc_mails, $oneUser->email);
            }
        }
        $notify_type = "ShiftChangeRequest Reply";
        $notify_type_details_id = $shiftChangeRequest->_id;
        $title = $shiftChangeRequest->title ?? "Shift Change Request - " . Carbon::now()->format('d-m-Y H:i:s');
        $info = [
            "first_name" => $user->first_name,
            "last_name"  => $user->last_name,
            "photo"      => $user->profile->photo ?? '',
            "info"       => $title,
            "message"    => $request->shift_change_reply,
            "notify_type" => $notify_type,
            "notify_type_details_id" => $notify_type_details_id,
            "tenant_id" => $user->tenant_id
        ];

        if (count($receiver_email) != 0 && $email_notification_status == 'Yes') {
            $management_user = $request->user();
            $ShiftChangeRequestData = ShiftChangeRequest::where("_id", $id)->with('user')->first();
            $reply_data = array("shift_change_reply" => $emailMessage);

            // $this->sendShiftChangeRequestNotificationMail($notify_type,$info,$sender_email,$receiver_email,$ShiftChangeRequestData,$cc_mails,$self_reply,$reply_data,$management_user,$timeoff_mail);
        }
        Notification::send($users, new Notifications($info));
        //    broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();

        return $this->successResponse([], 'Shift Change Request Updated Successfully.', 200);
    }






    public function sendShiftChangeRequestNotificationMail($notify_type, $info, $sender_email, $receiver_email, $ShiftChangeRequestData, $cc_mails, $self_reply, $reply_data, $management_user, $timeoff_mail)
    {

        $email_template = $notify_type == 'ShiftChangeRequest' ? 'emails.apply-shift-change' : 'emails.reply-shift-change';
        $company_logo = HOST_URL . '/images/logo.png';

        $leave_type_data = LeaveType::all();

        if ($management_user != null) {
            $management_user_designation = $management_user->profile->getDesignation->name ?? '';
            $management_user_emp_id = $management_user->profile->emp_id ?? '';
        }

        if ($reply_data != null) {
            $reply_msg = $reply_data['shift_change_reply'] ?? null;
            $reply_file = $reply_data['file'] ?? null;

            if ($reply_file != null && $reply_file != 'null') {
                $reply_file = HOST_URL . $reply_file;
            }
        }

        $applied_leave_user_attached_file = null;

        if ($ShiftChangeRequestData->files != null && $ShiftChangeRequestData->files != 'null' && $ShiftChangeRequestData->files != '') {
            $applied_leave_user_attached_file = $ShiftChangeRequestData->files;
        }

        $applied_user_full_name = ($ShiftChangeRequestData->user->first_name ?? '') . ' ' . ($ShiftChangeRequestData->user->last_name ?? '');

        if ($notify_type == 'ShiftChangeRequest') {

            $data_arr = array(
                'name' => $info['first_name'] . " " . $info['last_name'],
                'leave_link' => HOST_URL . '/shift-change-requests/' . $info['notify_type_details_id'],
                'company_logo' =>   $company_logo,
                'leave_reason' => $ShiftChangeRequestData->summary ?? '',
                'title' =>  $ShiftChangeRequestData->title ?? "Shift Change Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'designation' => $ShiftChangeRequestData->user->profile->getDesignation->name ?? '',
                'emp_id' => $ShiftChangeRequestData->user->profile->emp_id ?? '',
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'details' => $ShiftChangeRequestData->details ?? [],
            );
        } else {
            $data_arr = array(
                'management_user_name' => $info['first_name'] . " " . $info['last_name'],
                'management_user_designation' => $management_user_designation,
                'management_user_emp_id' => $management_user_emp_id,
                'name' =>  $applied_user_full_name,
                'leave_link' => HOST_URL . '/shift-change-requests/' . $info['notify_type_details_id'],
                'message' => ($info['message'] != 'null' && $info['message'] != null) ? $info['message'] : '',
                'company_logo' =>   $company_logo,
                'leave_reason' => $ShiftChangeRequestData->summary ?? '',
                'title' =>  $ShiftChangeRequestData->title ?? "Shift Change Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'designation' => $ShiftChangeRequestData->user->profile->getDesignation->name ?? '',
                'emp_id' => $ShiftChangeRequestData->user->profile->emp_id ?? '',
                'reply_msg' => $reply_msg ?? null,
                'reply_file' => $reply_file ?? null,
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'details' => $ShiftChangeRequestData->details ?? [],
            );
        }


        // dd($data_arr);
        Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email, $info, $timeoff_mail, $notify_type, $self_reply, $applied_user_full_name) {

            $subject = $applied_user_full_name . ' : ' . $info['info'];

            if ($notify_type == 'ShiftChangeRequest') {
                $message->from($sender_email);
                $message->to($receiver_email);
                // $message->to($timeoff_mail);
                $message->subject($subject);
            } else {
                $message->from($sender_email);
                $message->to($receiver_email);
                $message->cc([$timeoff_mail]);
                $message->replyTo($timeoff_mail, auth('api')->user()->first_name . ' ' . auth('api')->user()->last_name);
                $message->subject($subject);
            }
        });
    }


    public function cancelShiftChangeRequest(Request $request)
    {
        $user = $request->user();
        $shiftChangeRequestId = $request->input('shift_change_request_id');

        if (empty($shiftChangeRequestId)) {
            return response()->json([
                'message' => 'Shift change request ID is required.',
                'success' => false,
            ], 400);
        }

        $shiftChangeRequest = ShiftChangeRequest::find($shiftChangeRequestId);

        if (!$shiftChangeRequest) {
            return $this->errorResponse('Shift change request not found.', 404);
        }
        if ($shiftChangeRequest->user_id != $user->id) {
            return $this->errorResponse('You are not authorized to cancel this shift change request.', 403);
        }
        if ($shiftChangeRequest->leave_status != 1) {
            return $this->errorResponse('Only pending shift change requests can be cancelled.', 422);
        }

        $deleted = $shiftChangeRequest->delete();

        if ($deleted) {
            $this->deleteNotification($shiftChangeRequestId);
            return $this->successResponse([], "Shift change request cancelled successfully.", 200);
        } else {
            return $this->errorResponse('Failed to cancel shift change request.', 500);
        }
    }
    public function deleteNotification($id)
    {
        Log::info("Deleting notification triggered");
        // Notifications::where('data.data.notify_type_details_id',$id)->delete();
        // request to remove notifications after remove record
        // broadcast(new \App\Events\RealTimeCancleBroadcastNotification());
    }

    public function getShiftChangeRequestById($id)
    {
        $shiftChangeRequest = ShiftChangeRequest::with([
            'user:_id,first_name,last_name',
            'user.profile:user_id,photo,designation,custom_start_time,custom_end_time',
            'user.profile.getDesignation:designation_id,name',
        ])->where('_id', $id)->first();
        if (!$shiftChangeRequest) {
            return response()->json([
                'data' => "Shift Change Request not found.",
                'success' => false
            ], 404);
        }
        if ($shiftChangeRequest->approved_by != null) {
            $approvedByUsers = User::whereIn('_id', $shiftChangeRequest->approved_by)
                ->select('_id', 'first_name', 'last_name')
                ->get();
            $approvedByNames = $approvedByUsers->map(function ($user) {
                return $user->first_name . ' ' . $user->last_name;
            })->toArray();

            $shiftChangeRequest->approved_by = $approvedByNames;
        }

        return $this->successResponse($shiftChangeRequest, "shift change request view fetched", 200);
    }

    public function updateShiftChangeRequest(Request $request, $id)
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id ?? null;
        if (!$request->user()->hasPermission('edit_shifts')) {
            return $this->errorResponse("You are not allowed to update this request.", 403);
          }
        if ($request->has('details') && is_string($request->details)) {
            $decoded = json_decode($request->details, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $request->merge(['details' => $decoded]);
            } else {
                return $this->errorResponse('Invalid details JSON format.', 422);
            }
        }

        $request->validate([
            'reason'            => 'required|max:2500000',
            'reason_category'   => 'required|max:255',
            'shift_start_time'  => ['required', function ($attr, $value, $fail) {
                if (!\DateTime::createFromFormat('H:i', $value) && !\DateTime::createFromFormat('h:i A', $value)) {
                    $fail("The {$attr} field must be a valid time format (\"HH:mm\" or \"hh:mm AM/PM\").");
                }
            }],
            'shift_end_time'    => ['required', function ($attr, $value, $fail) {
                if (!\DateTime::createFromFormat('H:i', $value) && !\DateTime::createFromFormat('h:i A', $value)) {
                    $fail("The {$attr} field must be a valid time format (\"HH:mm\" or \"hh:mm AM/PM\").");
                }
            }],
            'details' => 'required|array|min:1',
            'details.*.date' => 'required|date',
            'updateFiles.*' => 'file|mimes:jpeg,png,pdf,docx|max:5120',
        ]);

                // Find the existing request and authorize the user
                $shiftChangeRequest = ShiftChangeRequest::where('_id', $id)
                    ->where('tenant_id', $tenantId)
                    ->first();
                
                if (!$shiftChangeRequest) {
                    return $this->errorResponse("Shift Change Request not found.", 404);
                }
                // Ensure user owns it
                if ($shiftChangeRequest->user_id !== $user->id) {
                    return $this->errorResponse("You are not authorized to update this shift change request.", 403);
                }
                $details = $request->details ?? [];
                $uniqueDates = collect($details)->pluck('date')->map(fn($date) => Carbon::parse($date)->format('Y-m-d'))->unique()->toArray();
                    
                $leaveTypeSubmitted = strtolower($request->leaveType);
                if ($leaveTypeSubmitted === 'oneday' && count($uniqueDates) !== 1) {
                    return $this->errorResponse("Oneday shift change should contain exactly one date.", 422);
                }
                if ($leaveTypeSubmitted === 'moreday' && count($uniqueDates) < 2) {
                    return $this->errorResponse("Moreday shift change should contain two or more dates.", 422);
                }

                $ShiftappliedDates = $this->checkPendingOrApprovedShiftChanges($user->id, $uniqueDates, $tenantId, $shiftChangeRequest->_id);
                if (!empty($ShiftappliedDates)) {
                    return $this->errorResponse("You already have a shift change applied on these dates: " . implode(', ', $ShiftappliedDates), 422);
                }

                // Block future year dates
                $currentYear = Carbon::now()->year;
                foreach ($uniqueDates as $date) {
                    if (Carbon::parse($date)->year > $currentYear) {
                        return $this->errorResponse("Dates beyond this year are not allowed.", 422);
                    }
                }
                $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
                $weeklyOffs = $tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];
                $weeklyOffDays = collect($weeklyOffs)->map(fn($day) => strtolower($day))->toArray();

                $holidays = Holiday::where('status', true)->get();
                $holidayDates = $holidays->flatMap(fn($holiday) =>
                    CarbonPeriod::create($holiday->start_date, $holiday->end_date)
                        ->map(fn($date) => $date->format('Y-m-d'))
                )->unique()->toArray();

                foreach ($uniqueDates as $date) {
                    $carbonDate = Carbon::parse($date);
                    if (in_array($carbonDate->format('Y-m-d'), $holidayDates)) {
                        return $this->errorResponse("{$date} is a holiday.", 422);
                    }
                    if (in_array(strtolower($carbonDate->format('D')), $weeklyOffDays)) {
                        return $this->errorResponse("{$date} falls on a weekly off.", 422);
                    }
                }
                $uploadedFiles = [];
                if ($request->hasFile('updateFiles')) {
                    foreach ($request->file('updateFiles') as $file) {
                        $uploadedFiles[] = '/storage/' . $file->storeAs('ShiftChange', uniqid() . '.' . $file->getClientOriginalExtension(), 'public');
                    }
                }
                $dates = collect($details)->pluck('date')->map(fn($d) => Carbon::parse($d));
                $startDate = $dates->min()->format('Y-m-d');
                $endDate   = $dates->max()->format('Y-m-d');
                $total_days = count($uniqueDates);

                $shiftChangeRequest->update([
                    'reason_category'    => $request->reason_category,
                    'summary'            => $request->reason,
                    'title'              => "Shift Change Request - " . now()->format('d-m-Y H:i:s'),
                    'start_date'         => $startDate,
                    'end_date'           => $endDate,
                    'total_days'         => $total_days,
                    'details'            => $details,
                    'seen_by'            => [],
                    'leave_status'       => 1, // 'Pending' or 'Submitted'
                    'files'              => $uploadedFiles,
                    'modified_status'    => 1, // 'Modified'
                    'tenant_id'          => $tenantId,
                    'shift_start_time'   => $request->shift_start_time,
                    'shift_end_time'     => $request->shift_end_time,
                    'leaveTypeSubmitted' => $leaveTypeSubmitted
                ]);

                try {
                    $email_notification_status = $tenantConfig->email_notification_status ?? 'No';
                    $timeoff_mail = $tenantConfig->timeoff_mail ?? '';
                    $host = request()->getHost();
                    $receiver_email_list = [];
                    $receiver_email_list[] = $timeoff_mail ?? '';

                    $notifyType = "ShiftChangeRequest";
                    $info = [
                        "first_name"             => $user->first_name,
                        "last_name"              => $user->last_name,
                        "photo"                  => $user->profile->photo ?? '',
                        "info"                   => $shiftChangeRequest->title,
                        "notify_type"            => $notifyType,
                        "notify_type_details_id" => $shiftChangeRequest->_id
                    ];

                    if ($host == config('constant.host')) {
                        $user = $request->user();
                        $reporters_email_list = getReceiverEmailList($user);
                        if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                            foreach ($reporters_email_list as $email) {
                                array_push($receiver_email_list, $email);
                            }
                        }
                    }
                    $receiver_email =  array_unique($receiver_email_list) ?? [];

                    $sender_email = $request->user()->email ?? '';
                    $self_reply = false;
                    if ($user->_id == $shiftChangeRequest->user->_id) {
                        $receiver_email_list[] = $timeoff_mail ?? '';
                        $self_reply = true;
                        if ($host == config('constant.host')) {
                            $reporters_email_list = getReceiverEmailList($user);
                            if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                                foreach ($reporters_email_list as $email) {
                                    array_push($receiver_email_list, $email);
                                }
                            }
                        }
                        $receiver_email = array_unique($receiver_email_list);
                    } else {
                        $receiver_email = [$shiftChangeRequest->user->email] ?? [];
                        $self_reply = false;
                    }
                    $reporterIds = getReporterIds($request->user());
                    $users  = User::WhereIn("_id", $reporterIds)->get();
                    $cc_mails = [];
                    foreach ($users as $oneUser) {
                        if (!in_array($oneUser->email, $receiver_email)) {
                            array_push($cc_mails, $oneUser->email);
                        }
                    }

                    // Send email notification
                    if (!empty($user->email) && !empty($receiverEmails) && $email_notification_status === 'Yes') {
                        $shiftChangeData = ShiftChangeRequest::where('_id', $shiftChangeRequest->_id)->with('user')->first();
                        $this->sendShiftChangeRequestNotificationMail(
                            $notifyType,
                            $info,
                            $user->email,
                            $receiverEmails,
                            $shiftChangeData,
                            $cc_mails,
                            false,
                            null,
                            null,
                            $timeoff_mail
                        );
                    }
                } catch (\Throwable $e) {
                    Log::error("Notification error: " . $e->getMessage());
                }
                Notification::send($users, new Notifications($info));
                return $this->successResponse(
                    null,
                    "Shift Change Request updated successfully",
                    200
                );
            }
}
