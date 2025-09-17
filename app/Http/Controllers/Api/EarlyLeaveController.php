<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Holiday;
use App\Models\Employee;
use App\Models\Settings;
use Carbon\CarbonPeriod;
use App\Models\Department;
use App\Models\LeaveStatus;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\ProjectMember;
use App\Models\ProjectManager;
use App\Models\EarlyLeaveRequest;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use App\Services\RolePermissionService;
use Illuminate\Support\Facades\Validator;
use App\Events\RealTimeMessageNotification;
use Illuminate\Support\Facades\Notification;

class EarlyLeaveController extends Controller
{

    public function store(Request $request)
    {
        try {
            $user = $request->user();
            $tenantId = $user->tenant_id ?? null;

            // Validate basic fields to align with frontend
            $request->validate([
                'reason'          => 'required|max:2500000',
                'summary'         => 'required|max:2500000',
                'date'            => 'required|date', // Changed to single date
                'intended_leave_time'  => 'required', // Added for the leave time
                'updateFiles'     => 'sometimes|array',
                'updateFiles.*'   => 'file|max:2048|mimes:jpg,jpeg,png,csv,txt,xls,pdf,doc,docs' // File size changed to 2MB (2048 KB) and types updated
            ]);

            $filePaths = [];
            if ($request->hasFile('updateFiles')) {
                $files = $request->file('updateFiles');
                if (!is_array($files)) {
                    $files = [$files];
                }
                foreach ($files as $file) {
                    $filename = uniqid() . '.' . $file->getClientOriginalExtension();
                    $path = $file->storeAs('EarlyLeaveRequest', $filename, 'public');
                    $filePaths[] = $path;
                }
            }

            $requestDate = Carbon::parse($request->date);

            // Year restriction check
            $currentYear = Carbon::now()->year;
            if ($requestDate->year > $currentYear) {
                return $this->errorResponse('Early Leave requests for the next year are not allowed. Please select a date within the current year.', 422);
            }
            $existingRequest = EarlyLeaveRequest::where('user_id', $user->id)
                ->where('start_date', $requestDate->format('Y-m-d'))
                ->exists();
            if ($existingRequest) {
                return $this->errorResponse('An Early Leave has already been applied for this date: ' . $requestDate->format('Y-m-d'), 422);
            }
            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            $weeklyOffs = $tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];
            $weeklyOffsMap = [
                'sun' => 0,
                'mon' => 1,
                'tue' => 2,
                'wed' => 3,
                'thu' => 4,
                'fri' => 5,
                'sat' => 6,
            ];
            $weeklyOffDays = array_map(function ($day) use ($weeklyOffsMap) {
                return $weeklyOffsMap[strtolower($day)] ?? null;
            }, $weeklyOffs);

            // Holiday dates
            $holidays = Holiday::where('status', true)->get();
            $holiday_dates = [];
            foreach ($holidays as $holiday) {
                $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
                foreach ($period as $dateItem) {
                    $holiday_dates[] = $dateItem->format('Y-m-d');
                }
            }

            // Check if the selected date is a working day
            if (in_array($requestDate->format('Y-m-d'), $holiday_dates)) {

                return $this->errorResponse('The selected date is a holiday. Please select a working day.', 422);
            }
            if (in_array($requestDate->dayOfWeek, $weeklyOffDays)) {
                return $this->errorResponse('The selected date is a weekly off day. Please select a working day.', 422);
            }

            // Create record
            $EarlyLeaveRequest = EarlyLeaveRequest::create([
                'user_id'          => $user->id,
                'tenant_id'      => $tenantId,
                'reason'           => $request->reason,
                'summary_request'  => $request->summary,
                'title'             => "Early Leave Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'start_date'       => $requestDate->format('Y-m-d'), // Use single date
                'end_date'         => $requestDate->format('Y-m-d'),   // Use single date
                'details'         => [['date' => $requestDate->format('Y-m-d')]],
                'leave_type'     => $request->leaveType ?? 'early_leave_request',
                'approved_by'        => [],
                'leave_status'   => 1,
                'files'          => $filePaths,
                'shift_end_time' => $request->intended_leave_time,
                'current_shift_start' => $request->current_shift_start ?? null,
            ]);


           $tenantConfigSetting = TenantConfig::where('tenant_id', $tenantId)->first();
            $email_notification_status = $tenantConfigSetting->email_notification_status ?? 'No';
            $timeoff_mail = $tenantConfigSetting->timeoff_mail ?? '';
            $host = request()->getHost();
            $receiver_email_list = [];
            $receiver_email_list[] = $timeoff_mail ?? '';

            $notify_type = "EarlyLeaveRequest";
            $title = $EarlyLeaveRequest->title;
            $notify_type_details_id = $EarlyLeaveRequest->_id;
            $info = [
                "first_name" => $user->first_name,
                "last_name"  => $user->last_name,
                "photo"      => $user->profile->photo ?? '',
                "info"       => $title,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
                'tenant_id' => $tenantId
            ];

            try {
                if ($host == config('constant.host')) {
                    $user = $request->user();
                    $reporters_email_list = getReceiverEmailList($user);
                    if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                        foreach ($reporters_email_list as $email) {
                            array_push($receiver_email_list, $email);
                        }
                    }
                }
             $receiver_email =  array_unique($receiver_email_list)??[];

             $sender_email = $request->user()->email??'';
                $self_reply = false;
                if($user->_id == $EarlyLeaveRequest->user->_id){
                    $receiver_email_list[] = $timeoff_mail??'';
                    $self_reply = true;
                    if($host == config('constant.host') ){
                        $reporters_email_list = getReceiverEmailList($user);
                        if(isset($reporters_email_list) && count($reporters_email_list) > 0){
                            foreach($reporters_email_list as $email){
                                array_push($receiver_email_list, $email);
                            }
                        }
                    }
                    $receiver_email = array_unique($receiver_email_list);
                }
                else{
                    $receiver_email = [$EarlyLeaveRequest->user->email]??[];
                    $self_reply = false;
                }
                $reporterIds = getReporterIds($request->user());
                $users  = User::WhereIn("_id",$reporterIds)->get();
                $cc_mails = []; 
                  foreach($users as $oneUser){
                            if(!in_array($oneUser->email, $receiver_email)){
                                array_push($cc_mails, $oneUser->email );
                            }
                    }
                // Send email if enabled
                if (!empty($sender_email) && !empty($receiver_email_list) && $email_notification_status === 'Yes') {
                    $shiftChangeData = EarlyLeaveRequest::where('_id', $EarlyLeaveRequest->_id)->with('user')->first();
                    $self_reply = false;
                    $reply_data = null;
                    $management_user = null;

                    $this->sendEarlyLeaveRequestNotificationMail(
                        $notify_type,
                        $info,
                        $sender_email,
                        $receiver_email_list,
                        $shiftChangeData,
                        $cc_mails,
                        $self_reply,
                        $reply_data,
                        $management_user,
                        $timeoff_mail
                    );
                }
            } catch (\Throwable $e) {
                // Do not block request on notification failures
            }
            
            if ($EarlyLeaveRequest) {
                 Notification::send($users, new Notifications($info));
                return $this->successResponse($EarlyLeaveRequest, "Early Leave Request applied successfully");
            }

            return $this->errorResponse('Failed to create Early Leave request', 500, [

                'general' => ['Failed to create Early Leave request']

            ]);
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while applying early leave request', 500, [

                'exception' => $e->getMessage()

            ]);
        }
    }

    public function getUserCurrentShiftDetails(Request $request)
    {
        try {

            $user = $request->user();
            $authUser = Auth::user();
            $tenantId = $user->tenant_id ?? null;

            // Tenant and User Validation
            if (!$tenantId || $tenantId !== $authUser->tenant_id) {
                return $this->errorResponse('Unauthorized: cross-tenant not permitted.', 403);
            }
            $shiftDetails = $user->profile;

            if (!$shiftDetails) {
                return $this->errorResponse(
                    'Shift details not found for this user.',
                    404,
                    ['shiftDetails' => ['Shift details not found.']]
                );
            }

            $data = [
                'current_shift_start' => $shiftDetails->custom_start_time,
                'current_shift_end' => $shiftDetails->custom_end_time,
            ];

            return $this->successResponse(
                $data,
                'Shift details retrieved successfully'
            );
        } catch (\Exception $e) {
            // You might want to log the actual exception message for debugging
            Log::error("Error fetching user shift details: " . $e->getMessage());

            return $this->errorResponse(
                'An error occurred while fetching shift details.',
                500,
                ['exception' => [$e->getMessage()]]
            );
        }
    }

    public function sendEarlyLeaveRequestNotificationMail($notify_type, $info, $sender_email, $receiver_email, $EarlyLeaveRequestData, $cc_mails, $self_reply, $reply_data, $management_user, $timeoff_mail)
    {

        $email_template = $notify_type == 'EarlyLeaveRequest' ? 'emails.apply-early-leave' : 'emails.reply-early-leave';
        $company_logo = HOST_URL . '/images/logo.png';

        if ($management_user != null) {
            $management_user_designation = $management_user->profile->getDesignation->name ?? '';
            $management_user_emp_id = $management_user->profile->emp_id ?? '';
        }

        if ($reply_data != null) {
            $reply_msg = $reply_data['early_leave_reply'] ?? null;
            $reply_file = $reply_data['file'] ?? null;

            if ($reply_file != null && $reply_file != 'null') {
                $reply_file = HOST_URL . $reply_file;
            }
        }

        $applied_leave_user_attached_file = null;

        if ($EarlyLeaveRequestData->files != null && $EarlyLeaveRequestData->files != 'null' && $EarlyLeaveRequestData->files != '') {
            $applied_leave_user_attached_file = $EarlyLeaveRequestData->files;
        }

        $applied_user_full_name = ($EarlyLeaveRequestData->user->first_name ?? '') . ' ' . ($EarlyLeaveRequestData->user->last_name ?? '');

        if ($notify_type == 'EarlyLeaveRequest') {

            $data_arr = array(
                'name' => $info['first_name'] . " " . $info['last_name'],
                'leave_link' => HOST_URL . '/early-leave-requests/' . $info['notify_type_details_id'],
                'company_logo' =>   $company_logo,
                'leave_reason' => $EarlyLeaveRequestData->summary ?? '',
                'title' =>  $EarlyLeaveRequestData->title ?? "Early Leave Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'designation' => $EarlyLeaveRequestData->user->profile->getDesignation->name ?? '',
                'emp_id' => $EarlyLeaveRequestData->user->profile->emp_id ?? '',
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'details' => $EarlyLeaveRequestData->details ?? [],
            );
        } else {
            $data_arr = array(
                'management_user_name' => $info['first_name'] . " " . $info['last_name'],
                'management_user_designation' => $management_user_designation,
                'management_user_emp_id' => $management_user_emp_id,
                'name' => $applied_user_full_name,
                'leave_link' => HOST_URL . '/early-leave-requests/' . $info['notify_type_details_id'],
                'message' => ($info['message'] != 'null' && $info['message'] != null) ? $info['message'] : '',
                'company_logo' =>   $company_logo,
                'leave_reason' => $EarlyLeaveRequestData->summary ?? '',
                'title' =>  $EarlyLeaveRequestData->title ?? "Early Leave Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'designation' => $EarlyLeaveRequestData->user->profile->getDesignation->name ?? '',
                'emp_id' => $EarlyLeaveRequestData->user->profile->emp_id ?? '',
                'reply_msg' => $reply_msg ?? null,
                'reply_file' => $reply_file ?? null,
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'details' => $EarlyLeaveRequestData->details ?? [],
            );
        }

        // dd($data_arr);
        Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email, $info, $timeoff_mail, $notify_type, $self_reply, $applied_user_full_name) {

            $subject = $applied_user_full_name . ' : ' . $info['info'];
            if ($notify_type == 'EarlyLeaveRequest') {
                $message->from($sender_email);
                $message->to($receiver_email);
                // $message->to($timeoff_mail);
                $message->subject($subject);
            } else {
                $message->from($sender_email);
                $message->to($receiver_email);
                $message->cc([$timeoff_mail]);
                $message->replyTo($timeoff_mail, Auth::user()->first_name . ' ' . Auth::user()->last_name);
                $message->subject($subject);
            }
        });
    }

    public function view(Request $request, $id)
    {
        try {
            $user = $request->user();
            $earlyLeaveRequest = EarlyLeaveRequest::where('_id', $id)
                ->where('tenant_id', $user->tenant_id)
                ->with([
                    'user:_id,first_name,last_name,email,department_id,tenant_id',
                    'user.profile:user_id,photo,department_id,designation,custom_start_time,custom_end_time',
                    'user.profile.department:_id,name',
                    'user.profile.getDesignation:designation_id,name',
                    'status:lsid,name'
                ])
                ->first();
            $intendedLeaveTime = $earlyLeaveRequest->shift_end_time; // e.g. "9:00 PM"
            $actualLeaveTime = $earlyLeaveRequest->user->profile->custom_end_time;
            $intended = Carbon::parse($intendedLeaveTime);
            $actual = Carbon::parse($actualLeaveTime);
            $diffInMinutes = $intended->diffInMinutes($actual);
            $hours = floor($diffInMinutes / 60);
            $minutes = $diffInMinutes % 60;
            $durationLeftEarly = "{$hours}h {$minutes}m";

            if (!$earlyLeaveRequest) {
                return $this->errorResponse('Early leave request not found.', 404);
            }
            if ($earlyLeaveRequest->approved_by != null) {
                $approvedByUsers = User::whereIn('_id', $earlyLeaveRequest->approved_by)
                    ->select('_id', 'first_name', 'last_name')
                    ->get();
                $approvedByNames = $approvedByUsers->map(function ($user) {
                    return $user->first_name . ' ' . $user->last_name;
                })->toArray();
                $earlyLeaveRequest->approved_by = $approvedByNames;
            }

            $formattedData = [
                'id' => $earlyLeaveRequest->id,
                'user_id' => $earlyLeaveRequest->user->id ?? null,
                'user_name' => ($earlyLeaveRequest->user->first_name ?? '') . ' ' . ($earlyLeaveRequest->user->last_name ?? ''),
                'user_photo' => $earlyLeaveRequest->user->profile->photo ?? null,
                'designation' => $earlyLeaveRequest->user->profile->getDesignation->name ?? 'N/A',
                'scheduled_shift' => $earlyLeaveRequest->user->profile->custom_start_time . ' to ' . $earlyLeaveRequest->user->profile->custom_end_time,
                'duration_left_early' => $durationLeftEarly,
                'actual_leave_time' => $earlyLeaveRequest->shift_end_time,
                'title' => $earlyLeaveRequest->title,
                'summary' => $earlyLeaveRequest->summary_request,
                'reason' => $earlyLeaveRequest->reason ?? 'No description provided.',
                'start_date' => $earlyLeaveRequest->start_date,
                'end_date' => $earlyLeaveRequest->end_date,
                'files' => $earlyLeaveRequest->files,
                'approved_by' => $earlyLeaveRequest->approved_by,
                'created_at' => $earlyLeaveRequest->created_at,
                'updated_at' => $earlyLeaveRequest->updated_at,
            ];
            return $this->successResponse($formattedData, "Early leave view fetched successfully");
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while viewing early leave request', 500, [
                'exception' => $e->getMessage()
            ]);
        }
    }


    public function getAllEarlyLeaveRequests(Request $request)
    {
        try {
            $user = $request->user();
            if(!$user->hasPermission('view_early_leave_requests')) {
                return $this->errorResponse('Unauthorized: You do not have permission to view early leave requests.', 403);
            }
            $per_page = $request->per_page ?? 10;
            $search = trim(preg_replace('/\s+/', ' ', $request->search ?? ''));
            $status = [1, 2, 4];

            if ($request->filled('filterStatus')) {
                $status = array_map('intval', json_decode($request->filterStatus, true));
                if (in_array(0, $status)) {
                    $status = [1, 2, 4];
                }
            }

            $query = EarlyLeaveRequest::with([
                'user:_id,first_name,last_name,email,department_id',
                'user.profile:user_id,photo,department_id,designation,custom_start_time,custom_end_time,reporter',
                'user.profile.department:_id,name',
                'user.profile.getDesignation:designation_id,name',
                'status:lsid,name'
            ])->where('tenant_id', $user->tenant_id)
                ->when($request->filled('reason_category'), function ($q) use ($request) {
                    $q->where('reason_category', $request->reason_category);
                })
                ->whereIn('leave_status', $status);
                  if ($user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                        $userIds = getUserIdsByReporter($user->_id);
                        $query->whereIn('user_id', $userIds)->orWhere('user_id', $user->id);
                    }
                    if (!$user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                        $query->where('user_id', $user->id);
                    }
            if (!empty($search) || ($request->filled('department') && $request->department !== 'all')) {
                $userQuery = User::where('tenant_id', $user->tenant_id);
                if (!empty($search)) {
                    $searchWords = explode(' ', $search);
                    $userQuery->where(function ($q) use ($searchWords) {
                        foreach ($searchWords as $word) {
                            $pattern = new \MongoDB\BSON\Regex(preg_quote($word), 'i');
                            $q->where(function ($q2) use ($pattern) {
                                $q2->where('first_name', $pattern)
                                    ->orWhere('last_name', $pattern);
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
            if ($request->filled('date')) {
                $dates = explode('to', $request->date);
                $startDate = Carbon::parse(trim($dates[0]))->startOfDay()->toDateString();
                $endDate = isset($dates[1]) ? Carbon::parse(trim($dates[1]))->endOfDay()->toDateString() : $startDate;

                $query->where(function ($q) use ($startDate, $endDate) {
                    $q->where('start_date', '>=', $startDate)
                        ->where('end_date', '<=', $endDate);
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
                ->with(['role' => fn($q) => $q->select('role_id', 'name')])
                ->select('_id', 'first_name', 'last_name', 'email', 'role_id')
                ->get()
                ->keyBy('_id');
            $results->getCollection()->transform(function ($requestItem) use ($approvedUsers) {
                $approvedByUsers = collect($requestItem->approved_by)->map(function ($id) use ($approvedUsers) {
                    $approvedUser = $approvedUsers->get($id);
                    return [
                        'id' => $approvedUser->_id,
                        'name' => $approvedUser->first_name . ' ' . $approvedUser->last_name,
                        'role' => $approvedUser->role->name ?? 'N/A'
                    ];
                })->values();
                $durationLeftEarly = null;
                if (!empty($requestItem->shift_end_time) && !empty($requestItem->user->profile->custom_end_time)) {
                    try {
                        $intended = Carbon::parse($requestItem->shift_end_time);
                        $actual = Carbon::parse($requestItem->user->profile->custom_end_time);
                        $diffInMinutes = $intended->diffInMinutes($actual);
                        $hours = floor($diffInMinutes / 60);
                        $minutes = $diffInMinutes % 60;
                        $durationLeftEarly = "{$hours}h {$minutes}m";
                    } catch (\Exception $e) {
                        $durationLeftEarly = null;
                    }
                }

                return [
                    '_id' => $requestItem->_id,
                    'name' => ($requestItem->user->first_name ?? '') . ' ' . ($requestItem->user->last_name ?? ''),
                    'designation' => $requestItem->user->profile->getDesignation->name ?? '',
                    'department' => $requestItem->user->profile->department->name ?? '',
                    'image' => $requestItem->user->profile->photo ?? null,
                    'reason' => $requestItem->reason ?? '',
                    'summary' => $requestItem->summary_request ?? '',
                    'date' => Carbon::parse($requestItem->start_date)->format('d-m-Y'),
                    'scheduled_shift' => ($requestItem->user->profile->custom_start_time ?? '') . ' to ' . ($requestItem->user->profile->custom_end_time ?? ''),
                    'leave_status' => $requestItem->status->name ?? 'Unknown',
                    'tl_approved' => $requestItem->tl_approved ?? false,
                    'duration_left_early' => $durationLeftEarly,
                    'approved_by' => $approvedByUsers
                ];
            });

            return $this->successResponse(pagination($results), 'Early Leave Request List', 200);
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while fetching early leave requests', 500);
        }
    }



    public function cancelEarlyLeaveRequest(Request $request)
    {
        try {
            $user = $request->user();
            $earlyLeaveRequestId = $request->input('early_leave_request_id');
             if(!$user->hasPermission('cancel_early_leaves')) {
                return $this->errorResponse('Unauthorized: You do not have permission to cancel early leave requests.', 403);
            }
            if (empty($earlyLeaveRequestId)) {
                return $this->errorResponse('Early Leave request ID is required.', 400, [
                    'early_leave_request_id' => ['Early Leave request ID is required.']
                ]);
            }

            $earlyLeaveRequest = EarlyLeaveRequest::find($earlyLeaveRequestId);

            if (!$earlyLeaveRequest) {

                $this->errorResponse('Early Leave request not found.', 404, [
                    'early_leave_request_id' => ['Early Leave request not found.']
                ]);
            }

            if ($earlyLeaveRequest->user_id != $user->id) {
                return $this->errorResponse('You are not authorized to cancel this Early Leave request.', 403, [
                    'early_leave_request_id' => ['You are not authorized to cancel this Early Leave request.']
                ]);
            }

            if ($earlyLeaveRequest->leave_status != 1) {
                return $this->errorResponse('Early Leave request can only be cancelled if it is in pending status.', 400, [
                    'early_leave_request_id' => ['Early Leave request can only be cancelled if it is in pending status.']
                ]);
            }
            $deleted = $earlyLeaveRequest->delete();

            if ($deleted) {
                $this->deleteNotification($earlyLeaveRequestId);

                return $this->errorResponse('Early Leave request cancelled successfully.', 200, [
                    'early_leave_request_id' => ['Early Leave request cancelled successfully.']
                ]);
            } else {
                return $this->errorResponse('Failed to cancel Early Leave request.', 500, [
                    'early_leave_request_id' => ['Failed to cancel Early Leave request.']
                ]);
            }
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while applying early leave request', 500, [

                'exception' => $e->getMessage()

            ]);
        }
    }
    public function deleteNotification($id)
    {
        Log::info("Deleting notification triggered");
        // Notifications::where('data.data.notify_type_details_id',$id)->delete();
        // request to remove notifications after remove record 
        // broadcast(new \App\Events\RealTimeCancleBroadcastNotification());
    }
    public function updateEarlyLeaveRequest(Request $request, $id)
    {
        try {

            $user = Auth::user();
            $tenantId = $user->tenant_id ?? null;
            $request->validate([
                // 'update_id'         => 'required|string',
                'reason'            => 'required|max:2500000',
                'summary'           => 'required|max:2500000',
                'date'              => 'required|date',
                'intended_leave_time' => 'required',
                'updateFiles'       => 'sometimes|array',
                'updateFiles.*'     => 'file|max:2048|mimes:jpg,jpeg,png,csv,txt,xls,pdf,doc,docs',
                'tl_approved'       => 'sometimes|boolean'
            ]);

            // Fetch request
            $EarlyLeaveRequest = EarlyLeaveRequest::find($id);

            if ($EarlyLeaveRequest->user_id !== $user->id) {
                return $this->errorResponse("You are not authorized to update this Early Leave Request.", 403);
            }

            // Handle file uploads
            $filePaths = $EarlyLeaveRequest->files ?? []; // Keep existing files
            if ($request->hasFile('updateFiles')) {
                $files = $request->file('updateFiles');
                if (!is_array($files)) {
                    $files = [$files];
                }
                foreach ($files as $file) {
                    $filename = uniqid() . '.' . $file->getClientOriginalExtension();
                    $path = $file->storeAs('EarlyLeaveRequest', $filename, 'public');
                    $filePaths[] = $path;
                }
            }

            $requestDate = Carbon::parse($request->date);

            // Year restriction
            $currentYear = Carbon::now()->year;
            if ($requestDate->year > $currentYear) {
                return $this->errorResponse("Early Leave requests for the next year are not allowed. Please select a date within the current year.", 422);
            }

            // Weekly offs & holidays check (same as store)
            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            $weeklyOffs = $tenantConfig->config['weekly_offs'] ?? ['sat', 'sun'];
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

            $holidays = Holiday::where('status', true)->get();
            $holiday_dates = [];
            foreach ($holidays as $holiday) {
                $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
                foreach ($period as $dateItem) {
                    $holiday_dates[] = $dateItem->format('Y-m-d');
                }
            }

            if (in_array($requestDate->format('Y-m-d'), $holiday_dates)) {
                return $this->errorResponse("The selected date is a holiday. Please select a working day.", 422);
            }
            if (in_array($requestDate->dayOfWeek, $weeklyOffDays)) {
                return $this->errorResponse("The selected date is a weekly off day. Please select a working day.", 422);
            }

            // Update request
            $EarlyLeaveRequest->update([
                'reason'              => $request->reason,
                'summary_request'     => $request->summary,
                'title'               => "Early Leave Request - " . Carbon::now()->format('d-m-Y H:i:s'),
                'start_date'          => $requestDate->format('Y-m-d'),
                'end_date'            => $requestDate->format('Y-m-d'),
                'details'             => [['date' => $requestDate->format('Y-m-d')]],
                'leave_type'          => $request->leaveType ?? $EarlyLeaveRequest->leave_type,
                'leave_status'        => 1,
                'files'               => $filePaths,
                'shift_end_time'      => $request->intended_leave_time,
                'tenant_id'           => $tenantId,
                'current_shift_start' => $request->current_shift_start ?? $EarlyLeaveRequest->current_shift_start,
            ]);

            // Notification logic (reuse from store)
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
            $receiver_email =  array_unique($receiver_email_list)??[];
              $sender_email = $request->user()->email??'';
                $self_reply = false;
                if($user->_id == $EarlyLeaveRequest->user->_id){
                    $receiver_email_list[] = $timeoff_mail??'';
                    $self_reply = true;
                    if($host == config('constant.host') ){
                        $reporters_email_list = getReceiverEmailList($user);
                        if(isset($reporters_email_list) && count($reporters_email_list) > 0){
                            foreach($reporters_email_list as $email){
                                array_push($receiver_email_list, $email);
                            }
                        }
                    }
                    $receiver_email = array_unique($receiver_email_list);
                }
                else{
                    $receiver_email = [$EarlyLeaveRequest->user->email]??[];
                    $self_reply = false;
                }
                $reporterIds = getReporterIds($request->user());
                $users  = User::WhereIn("_id",$reporterIds)->get();
                $cc_mails = []; 
                  foreach($users as $oneUser){
                            if(!in_array($oneUser->email, $receiver_email)){
                                array_push($cc_mails, $oneUser->email );
                            }
                    }

            $notify_type = "EarlyLeaveRequest";
            $title = $EarlyLeaveRequest->title;
            $notify_type_details_id = $EarlyLeaveRequest->_id;
            $info = [
                "first_name" => $user->first_name,
                "last_name"  => $user->last_name,
                "photo"      => $user->profile->photo ?? '',
                "info"       => $title,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
                "tenant_id" => $user->tenant_id
            ];

             if (!empty($sender_email) && !empty($receiver_email_list) && $email_notification_status === 'Yes') {
                    $shiftChangeData = EarlyLeaveRequest::where('_id', $EarlyLeaveRequest->_id)->with('user')->first();
                    // $this->sendEarlyLeaveRequestNotificationMail(
                    //     $notify_type,
                    //     $info,
                    //     $sender_email,
                    //     $receiver_email_list,
                    //     $shiftChangeData,
                    //     $cc_mails,
                    //     false,
                    //     null,
                    //     null,
                    //     $timeoff_mail
                    // );
                }
               Notification::send($users, new Notifications($info));
             //   broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
            return $this->successResponse($EarlyLeaveRequest, "Early Leave Request updated successfully");
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }
    public function getEarlyLeaveStats()
    {
        $user = Auth::user();
        $tenantId = $user->tenant_id ?? null;
        $now = Carbon::now();
        $startOfThisMonth = $now->copy()->startOfMonth();

        // Fetch shift change stats for the user
        $shiftChangeStats = EarlyLeaveRequest::where('tenant_id', $tenantId)->whereBetween('created_at', [$startOfThisMonth, $now])->get();

        $totalRequest = $shiftChangeStats->count();
        $approvedRequest = $shiftChangeStats->where('leave_status', 2)->count();
        $pendingRequest = $shiftChangeStats->where('leave_status', 1)->count();

        return $this->successResponse([
            'total_requests' => $totalRequest,
            'approved_requests' => $approvedRequest,
            'pending_requests' => $pendingRequest
        ], 'Early Leave Request Stats', 200);
    }
    
    public function getDepartmentWiseEarlyLeaveRequstStats(Request $request)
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
                $departmentLeaveCount = EarlyLeaveRequest::where('tenant_id', $tenantId)
                    ->whereIn('user_id', $userIds)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();
            }
        } else {
            $departmentLeaveCount = EarlyLeaveRequest::where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->count();
        }

        return $this->successResponse([
            'department_leave_count' => $departmentLeaveCount,
            'department_name' => $departmentName ?? 'All Departments',
        ], 'Department Wise shift Counts', 200);
    }


    public function update(Request $request, $id)
    {
        try {
            // Validate request with 'action' and (optional) 'approval_level'
            $request->validate([
                'early_leave_reply' => 'nullable|max:2500000',
                'action' => 'nullable|in:approve,reject'
            ]);

            // Fetch the early leave request with its applicant information
            $EarlyLeaveRequest = EarlyLeaveRequest::where("_id", $id)->with('user')->first();
            if (!$EarlyLeaveRequest) {
                return $this->errorResponse("Early Leave request not found.", 404);
            }

            $currentUser = $request->user();

            // Prevent self-approval
            if ($currentUser->_id == $EarlyLeaveRequest->user->_id) {
                return $this->errorResponse("You are not authorized to update your own early leave request.", 403);
            }

            // Prevent further approval if already approved (leave_status == 2)
            if ($EarlyLeaveRequest->leave_status == 2) {
                return $this->errorResponse("This leave request has already been approved.", 400);
            }

            // Check user permissions
            $canApproveLevel1 = $currentUser->hasPermission('early_leave_level_1_approval');
            $canApproveLevel2 = $currentUser->hasPermission('early_leave_level_2_approval');

            if (!$canApproveLevel1 && !$canApproveLevel2) {
                return $this->errorResponse("You are not authorized to approve or reject early leave requests.", 403);
            }

            // Get tenant configuration and determine two-level approval setting
            $tenantId = $currentUser->tenant_id;
            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            $isTwoLevelApprovalEnabled = $tenantConfig->config['two_level_approval'] ?? false;

            // Initialize variables from the existing record
            $approvedBy = $EarlyLeaveRequest->approved_by ?? [];
            $rejectedBy = $EarlyLeaveRequest->rejected_by ?? [];
            $newStatus = $EarlyLeaveRequest->leave_status; // 1: Pending, 2: Approved, 4: Rejected, 5: Review (pending Level2)
            $reply_data = ["early_leave_reply" => null, "file" => null];
            $emailMessage = $request->early_leave_reply;

            // Determine which approval level will be used based on input and permissions
            $requestedLevel = (int)$request->input('approval_level');
            if ($requestedLevel === 2 && $canApproveLevel2) {
                $approvalLevel = 2;
            } elseif ($requestedLevel === 1 && $canApproveLevel1) {
                $approvalLevel = 1;
            } else {
                $approvalLevel = $canApproveLevel2 ? 2 : 1;
            }

            $action = $request->input('action');
            if ($action === 'approve') {
                if ($isTwoLevelApprovalEnabled) {
                    if ($approvalLevel == 1) {
                        // In two-level mode, allow one Level1 approval only
                        if ($EarlyLeaveRequest->level1_approved) {
                            return $this->errorResponse("Level 1 approval has already been done. Awaiting Level 2 decision.", 400);
                        }
                        if (!$canApproveLevel1) {
                            return $this->errorResponse("You are not authorized to approve at Level 1.", 403);
                        }
                        if (!in_array($currentUser->_id, $approvedBy)) {
                            $approvedBy[] = $currentUser->_id;
                        }
                        // Mark Level1 as completed and set status to "Review" (pending Level2)
                        $newStatus = 5;
                        $level1Approved = true;
                    } elseif ($approvalLevel == 2) {
                        if (!$canApproveLevel2) {
                            return $this->errorResponse("You are not authorized to approve at Level 2.", 403);
                        }
                        // For Level2 action (either approve or reject), Level2 can act regardless of Level1, but:
                        // For approval, if Level1 is not done yet, we require that Level2 approval is final.
                        if ($action === 'approve') {
                            // If Level1 is not completed, Level2 approval will be final
                            if (!in_array($currentUser->_id, $approvedBy)) {
                                $approvedBy[] = $currentUser->_id;
                            }
                            $newStatus = 2; // Fully approved
                            $emailMessage = "Your early leave request has been Approved.";
                        }
                    }
                } else {
                    // Single-level approval mode: any approval action immediately approves.
                    if (!in_array($currentUser->_id, $approvedBy)) {
                        $approvedBy[] = $currentUser->_id;
                    }
                    $newStatus = 2;
                    $emailMessage = "Your early leave request has been Approved.";
                }
            } elseif ($action === 'reject') {
                if ($isTwoLevelApprovalEnabled) {
                    // In two-level mode, only Level2 approvers can reject.
                    if ($approvalLevel == 1) {
                        return $this->errorResponse("In two-level approval mode, only Level 2 approvers can reject the request.", 403);
                    } elseif ($approvalLevel == 2) {
                        if (!$canApproveLevel2) {
                            return $this->errorResponse("You are not authorized to reject at Level 2.", 403);
                        }
                        if (!in_array($currentUser->_id, $rejectedBy)) {
                            $rejectedBy[] = $currentUser->_id;
                        }
                        $newStatus = 4; // Rejected
                        $emailMessage = "Your early leave request has been Rejected.";
                    }
                } else {
                    // Single-level mode: allow rejection from either permission.
                    if (($approvalLevel == 1 && !$canApproveLevel1) || ($approvalLevel == 2 && !$canApproveLevel2)) {
                        return $this->errorResponse("You are not authorized to reject at the selected level.", 403);
                    }
                    if (!in_array($currentUser->_id, $rejectedBy)) {
                        $rejectedBy[] = $currentUser->_id;
                    }
                    $newStatus = 4;
                    $emailMessage = "Your early leave request has been Rejected.";
                }
            }

            // Build update data and include level1_approved flag if applicable in two-level mode
            $updateData = [
                'approved_by' => array_values(array_unique($approvedBy)),
                'rejected_by' => array_values(array_unique($rejectedBy)),
                'leave_status' => $newStatus,
            ];

            if ($isTwoLevelApprovalEnabled && isset($level1Approved) && $level1Approved === true) {
                $updateData['level1_approved'] = true;
            }

            $EarlyLeaveRequest->update($updateData);

           

            if (!empty($request->early_leave_reply) && strtolower($request->early_leave_reply) !== 'null') {
                $EarlyLeaveRequest->comments()->create([
                    'body' => $request->early_leave_reply,
                    'user_id' => $currentUser->_id,
                ]);
            }

            $tenantConfigSetting = TenantConfig::where('tenant_id', $currentUser->tenant_id)->first();
            $email_notification_status = $tenantConfigSetting->email_notification_status ?? 'No';
            $timeoff_mail = $tenantConfigSetting->timeoff_mail ?? '';
            $host = request()->getHost();
            $receiver_email_list = [];
            $receiver_email_list[] = $timeoff_mail ?? '';

            if ($host == config('constant.host')) {
                $reporters_email_list = getReceiverEmailList($currentUser);
                if (isset($reporters_email_list) && count($reporters_email_list) > 0) {
                    foreach ($reporters_email_list as $email) {
                        array_push($receiver_email_list, $email);
                    }
                }
            }
            $receiver_email = array_unique($receiver_email_list) ?? [];

            $sender_email = $request->user()->email ?? '';
            $self_reply = false;
            if ($currentUser->_id == $EarlyLeaveRequest->user->_id) {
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
                $receiver_email = [$EarlyLeaveRequest->user->email] ?? [];
                $self_reply = false;
            }

            $reporterIds = getReporterIds($request->user());
            $users = User::WhereIn("_id", $reporterIds)->get();
            $cc_mails = [];
            foreach ($users as $oneUser) {
                if (!in_array($oneUser->email, $receiver_email)) {
                    array_push($cc_mails, $oneUser->email);
                }
            }
            $notify_type = "EarlyLeaveRequest Reply";
            $notify_type_details_id = $EarlyLeaveRequest->_id;
            $title = $EarlyLeaveRequest->title ?? "Early Leave Request - " . Carbon::now()->format('d-m-Y H:i:s');
            $info = [
                "first_name" => $currentUser->first_name,
                "last_name" => $currentUser->last_name,
                "photo" => $currentUser->profile->photo ?? '',
                "info" => $title,
                "message" => $request->early_leave_reply,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
                'tenant_id' => $currentUser->tenant_id
            ];

            if (count($receiver_email) != 0 && $email_notification_status == 'Yes') {
                $management_user = $request->user();
                $EarlyLeaveRequestData = EarlyLeaveRequest::where("_id", $id)->with('user')->first();
                $reply_data = array("early_leave_reply" => $emailMessage);

                // $this->sendEarlyLeaveRequestNotificationMail($notify_type, $info, $sender_email, $receiver_email, $EarlyLeaveRequestData, $cc_mails, $self_reply, $reply_data, $management_user, $timeoff_mail);
            }
            Notification::send($users, new Notifications($info));
            // broadcast(new \App\Events\RealTimeMessageNotification("noti", $notify_type, $notify_type_details_id, now()))->toOthers();

            return $this->successResponse([
                'message' => "Early Leave Request updated successfully.",
                'success' => true
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse('An error occurred while updating the early leave request.', 500, [
                'exception' => $e->getMessage()
            ]);
        }
    }
}
