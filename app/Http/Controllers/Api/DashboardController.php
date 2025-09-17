<?php

namespace App\Http\Controllers\Api;

use Exception;
use Carbon\Carbon;
use App\Models\Flag;
use App\Models\User;
use App\Models\Employee;
use App\Models\BreakType;
use App\Models\Attendance;
use App\Models\ManageShift;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\Notifications;
use App\Traits\AttendanceHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use App\Models\AttendanceHoursSummary;
use App\Events\AttendanceSummaryUpdated;
use App\Notifications\SlackNotification;
use MongoDB\BSON\ObjectId;




class DashboardController extends Controller
{
    use AttendanceHelper;


    public function todayWorkingHours(Request $request)
    {
        $user = $request->user();
        $userId = $user->id;
        $in_meeting = $user->in_meeting;
        $attendanceId = $request->attendance_id;
          $attendance = Attendance::where("user_id", $user->id)->where('tenant_id', $user->tenant_id)
                                ->latest()
                                ->first();
        if($attendance['shift'] != 'over')
        {
        if ($attendanceId != '') {
            $attendances = Attendance::where('attendance_id', $attendanceId)->where('tenant_id', $user->tenant_id)->get();
        } else {
            $shiftStart = Attendance::where("shift", "start")
                ->where("user_id", $userId)
                ->where('tenant_id', $user->tenant_id)
                ->latest()
                ->first();

            if ($shiftStart && $shiftStart->attendance_id) {
                  $attendances = Attendance::where('attendance_id', $shiftStart->attendance_id)->where('tenant_id', $user->tenant_id)->get();
            }else{
                    $date = Carbon::parse(now())->timestamp;
                    $attendances = Attendance::where('date', $date)->where("user_id",$user->id)->where('tenant_id', $user->tenant_id)->get();
                    }
                 }
            }
                else{
                    $attendances = [];
                }


        if ($attendances->isEmpty()) {
            return $this->successResponse(['hours' => 0, 'minutes' => 0, 'seconds' => 0], 'Today Working Hours', 200);
        }

        $loginTime = 0;
        $logoutTime = 0;
        $breakStart = $breakEnd = [];
        $restroomStart = $restroomEnd = [];

        foreach ($attendances as $att) {
            $timestamp = is_object($att->time) ? $att->time->timestamp : (int) $att->time;
            $type = $att->type;
            $shift = $att->shift;
            $isRestroom = $att->non_consider_break_status ?? 0;

            if ($type === 'in') {
                if ($shift === 'start') {
                    $loginTime = $timestamp;
                } elseif ($shift === 'ongoing') {
                    $isRestroom ? $restroomEnd[] = $timestamp : $breakEnd[] = $timestamp;
                }
            } elseif ($type === 'out') {
                if ($shift === 'over') {
                    $logoutTime = $timestamp;
                } elseif ($shift === 'ongoing') {
                    $isRestroom ? $restroomStart[] = $timestamp : $breakStart[] = $timestamp;
                }
            }
        }

        sort($breakStart);
        sort($breakEnd);
        sort($restroomStart);
        sort($restroomEnd);

        $logoutTime = $logoutTime ? (int) $logoutTime : Carbon::now()->timestamp;

        $sessionDuration = $logoutTime - $loginTime;
        $breakDuration = 0;
        $restroomDuration = 0;

        $countBreaks = count($breakStart);
        for ($i = 0; $i < $countBreaks; $i++) {
            $start = $breakStart[$i];
            $end = $breakEnd[$i] ?? $logoutTime;
            $breakDuration += ($end - $start);
        }

        $countRestrooms = count($restroomStart);
        for ($i = 0; $i < $countRestrooms; $i++) {
            $start = $restroomStart[$i];
            $end = $restroomEnd[$i] ?? $logoutTime;
            $restroomDuration += ($end - $start);
        }

        $workingDuration = $sessionDuration - $breakDuration;

        // Format time like HH:MM:SS
        // $formattedTime = gmdate("H:i:s", $workingDuration);
        $hours = (int)gmdate("H", $workingDuration);
        $minutes = (int)gmdate("i", $workingDuration);
        $seconds = (int)gmdate("s", $workingDuration);

        return $this->successResponse(['hours' => $hours, 'minutes' => $minutes, 'seconds' => $seconds,'in_meeting' => $in_meeting], 'Today Working Hours', 200); 
    }

  public function breakButtonMessagesTenantSpecific(){
   $tenantId = Auth::user()->tenant_id;
    $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
    if (!$tenantConfig) {
        return $this->errorResponse('Tenant configuration not found', 404, ['Tenant configuration not found']);
    }
    $breakConfig = $tenantConfig->config['breaks'] ?? [];
    $enabledBreakTypes = [];
    $breakTypeMap = [
        'short' => 'Short Break',
        'long' => 'Long Break',
        'restroom' => 'Restroom Break',
        'break' => 'Break'
    ];
    foreach ($breakTypeMap as $configKey => $breakTypeName) {
        if (isset($breakConfig[$configKey]) && ($breakConfig[$configKey]['enabled'] ?? false)) {
            $breakType = BreakType::where('short', $breakTypeName)->orWhere('name', $breakTypeName)->first();
            if ($breakType) {
                $enabledBreakTypes[] = $breakType->short ?? $breakType->name;
            }
        }
    }
      $enabledBreakTypes[] = 'Clocking out';
    if (empty($enabledBreakTypes)) {
        return $this->errorResponse('No break types enabled for your organization.', 404, ['No break types enabled']);
    }

    return $this->successResponse($enabledBreakTypes, 'Enabled break types', 200);
  }
  

   
    public function StartClock(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $shift = "ongoing";
        $attendance_id = "attendance_" . Carbon::now()->timestamp . rand(1000, 9999);
        $non_consider_break_status = 0;
        $break_status = 0;
        $current_timestamp = Carbon::now()->timestamp;
        $employee = Employee::where('user_id', $user->id)->where('tenant_id', $tenantId)->first();

    
        $config = TenantConfig::where('tenant_id', $tenantId)->first();
        $breakConfig = $config->config['breaks'] ?? [];
        $shortBreakMin = $breakConfig['short']['duration'] ?? 0;
        $longBreakMin = $breakConfig['long']['duration'] ?? 0;
        $restroomBreakMin = $breakConfig['restroom']['duration'] ?? 0;
        $shortBreakEnabled = $breakConfig['short']['enabled'] ?? false;
        $longBreakEnabled = $breakConfig['long']['enabled'] ?? false;
        $restroomBreakEnabled = $breakConfig['restroom']['enabled'] ?? false;
        $restroomMaxAllow = $breakConfig['restroom']['max_allow'] ?? 0;
        /*
        * if current time is greater than shiftStartHour then start date should be 8:00am of current date;
        * if current time is less than shiftStartHour then start date should be 8:00am of the previous date.
        */
        $shiftStartTime = Carbon::parse($employee->custom_start_time);
          if (Carbon::now()->greaterThanOrEqualTo($shiftStartTime)) {
                $shift_start_date = Carbon::today()->setTime($shiftStartTime->hour, $shiftStartTime->minute);
            } else {
                $shift_start_date = Carbon::yesterday()->setTime($shiftStartTime->hour, $shiftStartTime->minute);
            }
        $attendances = Attendance::where("user_id", $user->id)->latest()->first();
        if ($attendances) {
            if (($attendances['type'] == "out") && ($attendances['shift'] == "ongoing") && $restroomBreakEnabled && $attendances['message'] == 'Restroom Break') {
                    $restBreakDuration = $current_timestamp - $attendances['time'];
                    $common = [
                        'date' => $shift_start_date,
                        'shift' => $shift,
                        'user_id' => $user->id,
                        'tenant_id' => $tenantId,
                        'attendance_id' => $attendances->attendance_id ?? $attendance_id,
                        'message_id' => $message->_id ?? '',
                    ];
         
                    $timeIn = $attendances['time'] + ($restroomBreakMin * 60);
                    $timeOut = $attendances['time'] + ($restroomBreakMin * 60);
     
                    $restroomBreakCount = 0;
                    $restroomBreakCount = Attendance::where('user_id', $user->id)
                            ->where('tenant_id', $tenantId)
                            ->where('date', $shift_start_date)
                            ->where('message', 'Restroom Break')
                            ->count();
                    
                    if ($longBreakEnabled && $restBreakDuration > ($longBreakMin * 60)) {
                        $break_status = 1;
                        $this->logBreak($common, $timeIn, $timeOut, "Long Break", false);
                    } elseif ($shortBreakEnabled && $restBreakDuration > ($shortBreakMin * 60) && $restBreakDuration <= ($longBreakMin * 60)) {
                        $break_status = 1;
                        $this->logBreak($common, $timeIn, $timeOut, "Short Break", false);
                    } elseif ($restroomBreakEnabled && $restBreakDuration > ($restroomBreakMin * 60) && $restroomBreakCount < $restroomMaxAllow) {
                        $this->logBreak($common, $timeIn, $timeOut, "Restroom Break", true);
                    } 
                
            }

            $duplicateStatus = $this->isDuplicateClockEventCall($attendances->type ?? '', 'Clocking in');
            if ($duplicateStatus) {
                return $this->errorResponse(
                    'Same type of clock event called! Plz,wait and retry!.',
                    400,
                );
            }

          if ($attendances->shift != 'over') {
                $attendance_id = $attendances->attendance_id ?? $attendance_id;
                $non_consider_break_status = ($break_status == 0) ? ($attendances->non_consider_break_status ?? 0) : 0;
                $shift_start_date = $attendances->date ?? $shift_start_date;
            } else {
                $over_attendance_primary_id = $attendances->_id;
                 $attendancesStart = Attendance::where("attendance_id", $attendances->attendance_id )->where('shift','start') ->latest()->first();
                $last_login_timastamp =  $attendancesStart->time ?? 0;
                $break_type = BreakType::where('bid',2)->first();
                 if(($current_timestamp- $last_login_timastamp)<MAX_TIME_FOR_NEW_SESSION_TIMESTAMP){
                        //update over to break
                        $attendance_id  =   $attendances->attendance_id ?? $attendance_id;
                        $non_consider_break_status  =   $attendances->non_consider_break_status ?? 0;
                         Attendance::where('_id', $over_attendance_primary_id )->update([
                                                        "type"          =>  "out",
                                                        "shift"         =>  "ongoing",
                                                        "message"       =>  $break_type->name ?? '',
                                                        "message_id"    =>  $break_type->_id ?? '',
                                                        "over_replaced_by_ongoing_for_sameday" => true,
                                            ]);
                                        }else{
                                            $shift = 'start';
                                        }
                                }
                            } else {
                                $shift = 'start';
                            }

        if (@$attendances->type != 'in') {
            $message = BreakType::firstOrCreate(
                ['name' => 'Clocking in'],
                [
                    'bid' => 5,
                    'short' => 'Clocking in',
                    'long' => '',
                    'name' => 'Clocking in',
                ]
            );

           Attendance::create([
                "type" => "in",
                "date" => $shift_start_date,
                "time" => $current_timestamp,
                "shift" => $shift,
                "user_id" => $user->id,
                'tenant_id' => $tenantId,
                "non_consider_break_status" => $non_consider_break_status,
                "message" => $message->short ?? 'Clocking in',
                "message_id" => $message->_id ?? '',
                "attendance_id" => $attendance_id,
            ]);
        }

        $message = "Clocking in";
        $label = "Clocking In";
     
        $today = Carbon::today()->format('d-m-Y');
        $shiftExists = ManageShift::where('user_id', $user->id)
            ->where('shift_date', $today)
            ->first();

        if (!$shiftExists) {
            $session = DB::getMongoClient()->startSession();
            $session->startTransaction();
            $manage_shift_request = new Request([
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'shift_start_from' => $today,
                'custom_shift_start' =>  $employee->custom_start_time,
                'custom_shift_end' => $employee->custom_end_time,
                'shiftType' => $user->profile->shift_type?? '',
                'status' => 1
            ]);
             $profileController = new ProfileController();
             $profileController->updateManageShifts($manage_shift_request);
            $session->commitTransaction();
        }

        try {
            // $user->notify(new SlackNotification($label, $attendance, $user, $message));
             $this->attendanceHoursSummary($request);
        } catch (\Throwable $e) {
            Log::error("Attendance Summary Error: " . $e->getMessage());
        }
           
        return $this->successResponse([],"Clocking in successfully",200);
    }

 


    public function StopClock(Request $request)
    {
        $user = $request->user();
        $shift = 'ongoing';
        $tenantId = $user->tenant_id;
        $force_break = $request->force_break ?? 0;
        $current_timestamp = Carbon::now()->timestamp;
        $employee = Employee::where('user_id', $user->id)->where('tenant_id', $tenantId)->first();
         if (!$employee) {
                return $this->errorResponse('Employee not found', 400, ['Employee not found']);
            }
        if (!isset($request->data) || !in_array($request->data, ['Clocking out', 'Restroom Break', 'Short Break', 'Long Break', 'Break'])) {
            return $this->errorResponse('Choose a valid Break Type', 400, ['Invalid action type']);
        }

        $config = TenantConfig::where('tenant_id', $tenantId)->first();
        $workingHours = $config->config['hours']['working_hours'] ?? '08:00:00';
        $breakConfig = $config->config['breaks'] ?? [];
        $maxDailyBreakMinutes = (int) ($breakConfig['max_daily_break_minutes'] ?? 60);
        $shortBreakEnabled = $breakConfig['short']['enabled'] ?? false;
        $longBreakEnabled = $breakConfig['long']['enabled'] ?? false;
        $restroomBreakEnabled = $breakConfig['restroom']['enabled'] ?? false;
        $BreakEnabled = $breakConfig['break']['enabled'] ?? false;
        $restroomMaxAllow = (int) ($breakConfig['restroom']['max_allow']);
        $expectedWorkingHours = Carbon::parse($workingHours)->hour;

      
        if (!$shortBreakEnabled && $request->data == 'Short Break') {
            return $this->errorResponse('Short Break is not available for your organization.', 400, ['Short Break not enabled']);
        } else if (!$longBreakEnabled && $request->data == 'Long Break') {
            return $this->errorResponse('Long Break is not available for your organization.', 400, ['Long Break not enabled']);
        } else if (!$restroomBreakEnabled && $request->data == 'Restroom Break') {
            return $this->errorResponse('Restroom Break is not available for your organization.', 400, ['Restroom Break not enabled']);
        } else if (!$BreakEnabled && $request->data == 'Break') {
            return $this->errorResponse('Break is not available for your organization.', 400, ['Break not enabled']);
        }
          /*
            * if current time is greater than shiftStartHour then start date should be shiftStartHour of current date
            * if current time is less than shiftStartHour then start date should be shiftStartHour of the last date
            */
        $shiftStartTime = Carbon::parse($employee->custom_start_time);
        if (Carbon::now()->greaterThanOrEqualTo($shiftStartTime)) {
            $shift_start_date = Carbon::today()->setTime($shiftStartTime->hour, $shiftStartTime->minute);
        } else {
            $shift_start_date = Carbon::yesterday()->setTime($shiftStartTime->hour, $shiftStartTime->minute);
        }

        $attendances = Attendance::where("user_id", $user->id)
            ->where('tenant_id', $tenantId)
            ->latest()
            ->first();
        $logingAt = Attendance::where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('message', 'Clocking in')
            ->where('shift', 'start')
            ->latest()
            ->first();

       $breakType = BreakType::where('name', $request->data)->first();

        if ($attendances) {
            $lastType = $attendances->type ?? '';
            $currentAction = $request->data ?? '';
            if ($lastType == 'out' && $currentAction != 'Clocking in') {
               if ($this->isDuplicateClockEventCall($lastType, $currentAction)) {
                    return $this->errorResponse('Same type of clock event called! Please wait and retry.', 409, ['type' => $lastType]);
                }
            }
        }
            $shift_start_date = $logingAt->date ?? $shift_start_date;
        if (in_array($request->data, ['Short Break', 'Long Break', 'Break']) && $force_break == 0) {
            $attendance_id = $logingAt ? $logingAt->attendance_id : null;
            if ($attendance_id && $this->checkExceedBreakTimeByAttendanceId($attendance_id, $maxDailyBreakMinutes)) {
                return $this->errorResponse('You have already taken your daily allotted break!', 403, ['type' => 'exceed_break']);
            }
        }

        $message = BreakType::where('name', $request->data)->first();
        $atHour = AttendanceHoursSummary::where('attendance_id', $logingAt['attendance_id'])->where('tenant_id', $tenantId)->first();

        $excess_hours_check = $expectedWorkingHours + 0.1;
        $actual_working_hours = 0;
        $w = 0;
        $m = 0;
        if ($logingAt) {
            $login_timestamp = $logingAt['time'];
            $logout_time = $current_timestamp - $login_timestamp;
            $total_session_hours = $logout_time / 3600;
            $hours = floor($total_session_hours);
            $minutes = round(($total_session_hours - $hours) * 60);
            $atHour = AttendanceHoursSummary::where('attendance_id', $logingAt->attendance_id)->where('tenant_id', $tenantId)->first();
            if ($atHour && isset($atHour->working_hours)) {
                $actual_working_hours = $atHour->working_hours / 3600;
                $w = floor($actual_working_hours);
                $m = round(($actual_working_hours - $w) * 60);
            }
        }

        // Flag for early break
          if ($logingAt && $total_session_hours < 1 && in_array($request->data, ['Short Break', 'Long Break', 'Restroom Break','Break'])) {
            Flag::create([
                'flag_topic' => 'Taken Break',
                'flag_details' => "{$user->first_name} took a break before completing 1 working hour.",
                'date' => $shift_start_date,
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'status' => 0,
            ]);
        }

        // Handle clocking out
        if ($request->data == 'Clocking out') {
            $shift = 'over';
            Flag::where('user_id', $user->id)->where('tenant_id', $tenantId)
                ->where('date', $shift_start_date)
                ->where('status', 1)
                ->delete();
          $restroomBreakCount = Attendance::where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->where('message', 'Restroom Break')
                ->where('date', $shift_start_date)
                ->count();

            if($restroomBreakEnabled){
              if ($restroomBreakCount > $restroomMaxAllow ) {
                 Flag::create([
                    'flag_topic' => 'Excessive Restroom Breaks',
                    'flag_details' => "{$user->first_name} took {$restroomBreakCount} restroom breaks (limit: {$restroomMaxAllow}).",
                    'date' => $shift_start_date,
                    'user_id' => $user->id,
                    'tenant_id' => $tenantId,
                    'status' => 1,
                ]);
            }
        }

            if ($actual_working_hours > 0) {
                if ($actual_working_hours < $expectedWorkingHours) {
                    Flag::create([
                        "flag_topic" => "Not Completed Working Hours",
                        "flag_details" => "$user->first_name is working $w hours and $m minutes today (expected: $expectedWorkingHours hours).",
                        "date" => $shift_start_date,
                        "user_id" => $user->id,
                        "tenant_id" => $tenantId,
                        "status" => 1,
                    ]);
                } elseif ($actual_working_hours > $excess_hours_check) {
                    Flag::create([
                        "flag_topic" => "Excess Working Hours",
                        "flag_details" => "$user->first_name is working $w hours and $m minutes today (expected: $expectedWorkingHours hours).",
                        "date" => $shift_start_date,
                        "user_id" => $user->id,
                        "tenant_id" => $tenantId,
                        "status" => 1,
                    ]);
                }
            }

            $breakCount = Attendance::where('user_id', $user->id)
                ->where('tenant_id', $tenantId)
                ->whereIn('message', ["Long break", "Short break", "Break"])
                ->where('date', $shift_start_date)
                ->get()
                ->filter(function ($attendance) use ($current_timestamp) {
                    $break_diff = $current_timestamp - $attendance['time'];
                    return $break_diff < 3600; // Less than 1 hour
                })
                ->count();

            if ($breakCount >= 1) {
                Flag::create([
                    "flag_topic" => "Pre-Clock-Out Break",
                    "flag_details" => "$user->first_name has taken $breakCount breaks in the last working hour.",
                    "date" => $shift_start_date,
                    "user_id" => $user->id,
                    "tenant_id" => $tenantId,
                    "status" => 1,
                ]);
            }
        }

        $non_consider_break_status = ($request->data == 'Restroom Break') ? 1 : 0;

        // Create or update attendance record
        if (!$attendances || $attendances->type != 'out') {
            $attendance = Attendance::create([
                "type" => "out",
                "time" => $current_timestamp,
                "date" => $shift_start_date,
                "shift" => $shift,
                "user_id" => $user->id,
                "tenant_id" => $tenantId,
                "non_consider_break_status" => $non_consider_break_status,
                "message" => $request->data,
                "message_id" => $message->_id ?? '',
                "attendance_id" => $logingAt->attendance_id ?? 'Not Found',
            ]);
        } else {
            $attendance = Attendance::where("_id", $attendances->_id)->update([
                "type" => "out",
                "time" => $current_timestamp,
                "date" => $shift_start_date,
                "shift" => $shift,
                "user_id" => $user->id,
                "tenant_id" => $tenantId,
                "non_consider_break_status" => $non_consider_break_status,
                "message" => $request->data,
                "message_id" => $message->_id ?? '',
                "attendance_id" => $logingAt->attendance_id ?? 'Not Found',
            ]);
        }

        $breakType = BreakType::where('name', $request->data)->first();
        $notification_message = (@$breakType->long ?? '') . " " . $request->data;
        $label = @$breakType->short ?? $request->data;

        // try {
        //     $user->notify(new SlackNotification($label, $attendance, $user, $notification_message));
        // } catch (\Throwable $e) {
        // }
           
            $this->attendanceHoursSummary($request);
            if($request->data == 'Clocking out'){
                return $this->successResponse($request->data, "Successfully $request->data", 200);
            }else{
                return $this->successResponse($request->data, "Successfully Taken $request->data", 200);
            }
    }

      private function logBreak(array $common, int $timeIn, int $timeOut, string $message, bool $isRestroomBreak = false): void
    {
        $nonConsiderBreakStatus = $isRestroomBreak ? 1 : 0;
        Attendance::create(array_merge($common, [
            'type' => 'in',
            'time' => $timeIn,
            'non_consider_break_status' => $nonConsiderBreakStatus,
            'message' => $message,
        ]));

        Attendance::create(array_merge($common, [
            'type' => 'out',
            'time' => $timeOut,
            'non_consider_break_status' => $nonConsiderBreakStatus,
            'message' => $message,
        ]));
    }
   


    public function attendanceHoursSummary(Request $request)
    {

        $method = '';
        if ($request->has('method')) {
            $method = $request->method ?? '';
        }

        if ($method != 'cron_logout') {
            if ($request->user()->hasPermission('is_reporter') || $request->user()->hasAllPermissions()) {
                $user_id = @$request->id ?? $request->user()->_id;
                if (Auth::user()->_id != $user_id) {
                    return ['status' => false, 'message' => 'you have no permission to update others work summary'];
                }
            }
        }
         
        $user = User::where("_id", $request->id)->first(['first_name', 'last_name','tenant_id','in_meeting']) ?? $request->user();
        $employee = Employee::where('user_id', $user->id)->where('tenant_id', $user->tenant_id)->first();
        $shiftStartTime = Carbon::parse($employee->custom_start_time);
        $date = Carbon::today()->setTime($shiftStartTime->hour, $shiftStartTime->minute);

        $date = Carbon::today()->setTime($shiftStartTime->hour, $shiftStartTime->minute);
        $attendance_id = '';
        $modified_status = false;
        $modified_by = '';

        if ($request->has('attendance_id')) {
            $attendance_id = $request->attendance_id ?? '';
        }

        if ($method == 'update_logout_time') {
            $modified_status = true;
            $modified_by = Auth::user()->id;
        }

        if ($attendance_id != '') {
            $attendances = Attendance::where('attendance_id', $attendance_id)->where('tenant_id', $user->tenant_id)->get();
        } else {
            $shiftStart = Attendance::where("shift", 'start')->where('tenant_id', $user->tenant_id)
                ->where("user_id", $user->id)->where('tenant_id', $user->tenant_id)
                ->latest()
                ->first();

            if (isset($shiftStart) && isset($shiftStart->attendance_id)) {
                $attendances = Attendance::where('attendance_id', $shiftStart->attendance_id)->where('tenant_id', $user->tenant_id)->get();
            } else {
                $attendances = Attendance::where('date', $date)->where("user_id", $user->id)->where('tenant_id', $user->tenant_id)->get();
            }
        }

        $sessionStartDate = '';
        $workingStatus = '';
        $attendance_timestamp = 0;
        $non_consider_break_status = 0;
        $loginTimeStamp = 0;
        $logoutTimeStamp = 0;
        $break_start_timestamp_arr = [];
        $break_back_timestamp_arr = [];
        $restroom_break_start_timestamp_arr = [];
        $restroom_break_back_timestamp_arr = [];
        $all_timestamps = [];


        foreach ($attendances as $iterate => $attendance) {
            $attendance_id = $attendance->attendance_id;
            $attendance_timestamp = $attendance->time;
            $non_consider_break_status = $attendance->non_consider_break_status ?? 0;

            if ($attendance->type == "in") {
                if ($attendance->shift == "start") {
                    $loginTimeStamp =  $attendance_timestamp;
                    $sessionStartDate = $attendance->date;
                    $workingStatus = "Online";
                } else if ($attendance->shift == "ongoing") {
                    $workingStatus = "Online";
                    if ($non_consider_break_status == 1) {
                        array_push($restroom_break_back_timestamp_arr, $attendance_timestamp);
                    } else {
                        array_push($break_back_timestamp_arr, $attendance_timestamp);
                    }
                }
            } else {
                if ($attendance->shift == "over") {
                    $logoutTimeStamp =  $attendance_timestamp;
                    $workingStatus = "Offline";
                } else if ($attendance->shift == "ongoing") {
                    $workingStatus = "On Break";
                    if ($non_consider_break_status == 1) {
                        array_push($restroom_break_start_timestamp_arr, $attendance_timestamp);
                    } else {
                        array_push($break_start_timestamp_arr, $attendance_timestamp);
                    }
                }
            }
        
            array_push($all_timestamps, $attendance_timestamp);
        }
        if ($user->in_meeting) {
            $workingStatus = "In Meeting";
        }

        sort($break_start_timestamp_arr);
        sort($break_back_timestamp_arr);
        sort($restroom_break_start_timestamp_arr);
        sort($restroom_break_back_timestamp_arr);
        sort($all_timestamps);

        $all_timestamps_max = end($all_timestamps);

        $session_hours = 0;
        $break_hours = 0;
        $working_hours = 0;
        $rest_room_hours = 0;

        if ($logoutTimeStamp == 0) {
            $logoutTimeStamp = Carbon::now()->timestamp;
        }

        $logoutTimeStamp = $this->convertRoundPreviousTimestamp($logoutTimeStamp);
        $loginTimeStamp = $this->convertRoundPreviousTimestamp($loginTimeStamp);

        $session_hours = ($logoutTimeStamp - $loginTimeStamp);

        if (count($restroom_break_start_timestamp_arr) > 0) {
            $rest_room_hours = $this->sumOfsubstractedResultsOfTwoArrays($restroom_break_start_timestamp_arr, $restroom_break_back_timestamp_arr, $logoutTimeStamp);
        }

        if (count($break_start_timestamp_arr) > 0) {
            $break_hours = $this->sumOfsubstractedResultsOfTwoArrays($break_start_timestamp_arr, $break_back_timestamp_arr, $logoutTimeStamp);
        }

        $break_hours = $this->convertRoundPreviousTimestamp($break_hours);
        $working_hours = $session_hours - $break_hours;

        $updateSummary = AttendanceHoursSummary::updateOrCreate(
            [
                'attendance_id' =>  $attendance_id,
                'tenant_id' => $user->tenant_id,
            ],
            [
                "user_id" => $user->id,
                "date" =>  $sessionStartDate,
                "session_hours"     => ($session_hours),
                "working_hours"     => ($working_hours),
                "break_hours"       => ($break_hours),
                "rest_room_hours"   => ($rest_room_hours),
                'working_status' => $workingStatus,
                "status" => true,
                "modified_status" => $modified_status,
                "modified_by" => $modified_by
            ]
        );

        if ($updateSummary != null) {
            event(new AttendanceSummaryUpdated(
                $user->id,
                $workingStatus,
                $session_hours,
                $working_hours,
                $break_hours,
                $rest_room_hours
            ));

            return ['status' => true, 'message' => 'work summary updated'];
        } else {
            return ['status' => false, 'message' => 'work summary not updated'];
        }
    }


    private function convertToTimestamp($dateTime)
    {
        if (is_numeric($dateTime)) {
            return (int) $dateTime;
        }

        try {
            return Carbon::parse($dateTime)->timestamp;
        } catch (\Exception $e) {
            return Carbon::now()->timestamp;
        }
    }

    public function breakButtonStatus(Request $request)
    {
        $user = $request->user();
        $attendance = Attendance::where('user_id', $user->id)
            ->latest()
            ->select('type', 'shift', 'message')
            ->first();

        return $this->successResponse([
            'type' => $attendance->type ?? 'out',
            'shift' => $attendance->shift ?? '',
            'break_name'=> $attendance->message ?? 'Clocking out'
        ], 'Break type retrieved successfully.', 200);
    }


    public function allNotifications(Request $request)
    {
        $user = $request->user();

        $search = trim(preg_replace('/\s+/', ' ', $request->search ?? ''));
        $searchTerms = $search ? explode(' ', $search) : [];

        $status = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14];
        if ($request->filterNotificationType) {
            $filterStatus = array_map('intval', json_decode($request->filterNotificationType));
            if (!in_array(0, $filterStatus)) {
                $status = $filterStatus;
            }
        }

        $statusNames = [
            1 => 'Daily Update',
            2 => 'LeaveRequest',
            3 => 'Broadcast',
            4 => 'Waiver Request',
            5 => 'Update Reminder',
            6 => 'ShiftChangeRequest',
            7 => 'EarlyLeaveRequest',
            8 => 'Daily Update Reply',
            9 => 'Leave Reply',
            10 => 'Broadcast Reply',
            11 => 'Waiver Request Reply',
            12 => 'ShiftChangeRequest Reply',
            13 => 'EarlyLeaveRequest Reply',
            14 => 'Auto Logout Reminder'
        ];

        $status = array_map(fn($v) => $statusNames[$v] ?? $v, $status);
        $readStatus = $request->filterReadStatus ?
            array_map('intval', json_decode($request->filterReadStatus)) : [0, 1];


        $perPage = $request->per_page ?? 5;

        $query = Notifications::where('notifiable_id', $user->id)
            ->where('data.data.tenant_id', $user->tenant_id)
            ->whereIn('data.data.notify_type', $status);
        if (count($readStatus) === 1) {
            if ($readStatus[0] === 0) {
                $query->whereNotNull('read_at');
            } else {
                $query->whereNull('read_at');
            }
        }
        if ($request->date) {
            $dates = explode('to', $request->date);
            $startDate = trim($dates[0]);
            $endDate = trim($dates[1] ?? $dates[0]);

            $query->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay()
            ]);
        }

        if ($search) {
            $query->where(function ($q) use ($searchTerms, $search) {
                if (count($searchTerms) >= 2) {
                    $firstName = $searchTerms[0];
                    $lastName = implode(' ', array_slice($searchTerms, 1));
                    $q->where('data.data.first_name', 'like', "{$firstName}%")
                        ->where('data.data.last_name', 'like', "{$lastName}%");
                } else {
                    $q->where('data.data.first_name', 'like', "{$search}%")
                        ->orWhere('data.data.last_name', 'like', "{$search}%");
                }

                $q->orWhere('data.data.info', 'like', "{$search}%")
                    ->orWhere('data.data.notify_type', 'like', "{$search}%");
            });
        }

        $notifications = $query->orderBy('created_at', 'desc')->paginate($perPage);
        $notificationsPaginated = pagination($notifications);
        $unreadCount = Notifications::where('notifiable_id', $user->id)
            ->where('data.data.tenant_id', $user->tenant_id)
            ->whereNull('read_at')
            ->count();

        return $this->successResponse([
            'notification' => $notificationsPaginated,
            'count' => $unreadCount,
        ], "Notifications fetched Successfully", 200);
    }
}
