<?php

namespace App\Traits;

use DateTime;
use Carbon\Carbon;
use App\Models\Flag;
use App\Models\User;
use App\Models\Leave;
use App\Models\Holiday;
use App\Models\Employee;
use App\Models\Settings;
use Carbon\CarbonPeriod;
use App\Models\BreakType;
use App\Models\ShiftType;
use App\Models\Attendance;
use App\Models\ManageShift;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

use Illuminate\Support\Facades\Mail;
use App\Models\AttendanceHoursSummary;

trait AttendanceHelper
{

    function secondsToTime($seconds_time)
    {
        if ($seconds_time < 24 * 60 * 60) {
            return gmdate('H:i', $seconds_time);
        } else {
            $hours = floor($seconds_time / 3600);
            $minutes = floor(($seconds_time - $hours * 3600) / 60);
            if ($minutes < 10) {
                $minutes = "0" . $minutes;
            }
            return "$hours:$minutes";
        }
    }

    function checkHolidayOrNot($date, $tenant_id)
    {
        $holidaysExistCount = Holiday::where('start_date', '<=', $date->format("Y-m-d"))
            ->where('end_date', '>=', $date->format("Y-m-d"))
            ->where(function ($query) {
                $query->where('status', true);
            })->where('tenant_id', $tenant_id)
            ->oldest('start_date')->count();

        return $holidaysExistCount > 0 ? 'Yes' : 'No';
    }

    function checkIsOnLeave($date, $user_id, $tenant_id)
    {
        $leaveExistCount = Leave::where('start_date', '<=', $date->format("Y-m-d"))
            ->where('end_date', '>=', $date->format("Y-m-d"))
            ->where(function ($query) {
                $query->where('leave_status', 2);
            })
            ->where('user_id', $user_id)->where('tenant_id', $tenant_id)
            ->count();

        return $leaveExistCount > 0 ? 'Yes' : 'No';
    }

    public function getShiftTypeHelper($user_id, $date)
    {
        $employee = Employee::where('user_id', $user_id)->first();

        if ($employee) {
            // Compose shift details from employee document
            $shift_type = $employee->shift_type ?? '';
            $time_slot_start = $employee->custom_start_time ?? '';
            $time_slot_end = $employee->custom_end_time ?? '';

            if ($shift_type != '' || $time_slot_start != '' || $time_slot_end != '') {
                return [
                    'time_slot_start' => $time_slot_start,
                    'time_slot_end' => $time_slot_end,
                    'shift_type' => $shift_type,
                    'status' => true
                ];
            }
        }

        // Fallback if employee or shift info not found
        return ['status' => false];
    }




    /**
     * individual user attendance details
     */
    public function OneUserAttendanceDetails(String $user_id, String $dateStartRange, String $dateEndRange)
    {
        $user = User::with('profile')->find($user_id);
        $config = TenantConfig::where('tenant_id', $user->tenant_id)->first();
        $thresholds = $config->config['thresholds']['details'] ?? [];
        $grace_period = $thresholds['grace_period'] ?? 0;
        $halfDayThreshold = ($thresholds['half_day_threshold'] ?? 60) * 60; // minutes -> seconds
        $fullDayThreshold = ($thresholds['full_day_threshold'] ?? 300) * 60;

        $weeklyOffs = $config->config['weekly_offs'] ?? ['sat', 'sun'];



        $startDate = $dateStartRange ? Carbon::parse($dateStartRange)->startOfDay() : Carbon::now()->startOfWeek();
        $endDate   = $dateEndRange ? Carbon::parse($dateEndRange)->endOfDay() : Carbon::now()->endOfWeek();

        $attendanceSummaries = AttendanceHoursSummary::where("user_id", $user->id)
            ->where('tenant_id', $user->tenant_id)
            ->whereBetween('date', [$startDate, $endDate])
            ->get()
            ->groupBy(fn($item) => Carbon::parse($item->date)->format('Y-m-d'));

        $attendanceDetails = Attendance::where('user_id', $user->id)
            ->where('tenant_id', $user->tenant_id)
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn($item) => Carbon::parse($item->date)->format('Y-m-d'));

        // 🔹 Iterate date range
        $period = CarbonPeriod::create($startDate, $endDate);
        $detailedAttendances = collect();

        foreach ($period as $date) {
            $dateKey = $date->format('Y-m-d');
            $summaries = $attendanceSummaries[$dateKey] ?? collect();
            $attendances = $attendanceDetails[$dateKey] ?? collect();

            // Totals
            $totalHours = $summaries->sum("working_hours");
            $breakHours = $summaries->sum("break_hours");
            $sessionHours = $summaries->sum("session_hours");
            $restRoomHours = $summaries->sum("rest_room_hours");

            // Detect login/logout
            $login = optional($attendances->firstWhere('shift', 'start'))->time ?? null;
            $logout = optional($attendances->firstWhere('shift', 'over'))->time ?? null;

            // Convert to formatted time
            $loginFormatted = $login ? date("h:i A", $login) : null;
            $logoutFormatted = $logout ? date("h:i A", $logout) : null;

            // Weekends & Holidays
            $isWeekEnd = in_array(strtolower($date->format("D")), $weeklyOffs) ? 'Yes' : 'No';
            $isHoliday = $this->checkHolidayOrNot($date, $user->tenant_id);
            $isOnLeave = $this->checkIsOnLeave($date, $user->_id, $user->tenant_id);

            $isPresent = $login ? 'P' : 'A';
            $sessionType = '';
            if ($isPresent == 'P') {
                if ($totalHours >= $fullDayThreshold) {
                    $sessionType = 'Full Day';
                } elseif ($totalHours >= $halfDayThreshold) {
                    $sessionType = $logout ? 'Half Day' : 'Continue';
                } elseif ($totalHours > 0) {
                    $sessionType = 'Less Than Half Day';
                }
            }

            // Shift Late Detection
            $shift_start_time = $user->profile->custom_start_time ?? null;
            $isLate = 'No';
            if ($shift_start_time && $login) {
                $shiftInTimestamp = strtotime($date->format("Y-m-d") . ' ' . $shift_start_time);
                if ($login >= ($shiftInTimestamp + $grace_period * 60)) {
                    $isLate = 'Yes';
                }
            }

            // Collect data
            $detailedAttendances->push([
                "day" => $date->format("l"),
                "date" => $date->format("d/m/Y"),
                "work_time" => $this->secondsToTime($totalHours),
                "break_time" => $this->secondsToTime($breakHours),
                "session_time" => $this->secondsToTime($sessionHours),
                "rest_room_time" => $this->secondsToTime($restRoomHours),
                "sessions" => $attendances,
                "login" => $loginFormatted,
                "logout" => $logoutFormatted,
                "session_type" => $sessionType,
                "IsPresent" => $isPresent,
                "isLate" => $isLate,
                "IsHoliday" => $isHoliday,
                "IsWeekEnd" => $isWeekEnd,
                "IsOnLeave" => $isOnLeave,
            ]);
        }

        return [
            'user' => $user,
            'attendance' => $detailedAttendances
        ];
    }


    /**
     * individual user attendance details
     */
    // public function OneUserAttendanceDetailsForCSV_original($user,String $dateStartRange,String $dateEndRange,int $grace_period)
    // {

    //     // $SettingsData = Settings::first();
    //     // $grace_period = $SettingsData->grace_period??15;
    //     // $grace_unit = $SettingsData->grace_unit??'m';

    //     // if($grace_unit == 'm'){

    //     //     $grace_period = $grace_period*60;
    //     // }
    //     // else if($grace_unit == 'h'){
    //     //     $grace_period = $grace_period*60*60;
    //     // }
    //     // else{
    //     //     $grace_period = $grace_period;
    //     // }

    //     $user_id = $user->_id ??'';

    //     //$user = User::with(['profile','address:user_id,phone'])->find($user_id);
    //     //dd($user->profile->custom_start_time);
    //     //dd($user->profile->reporter);
    //     //dd($user->profile->reporterDetails->first_name);
    //     $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
    //     $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');

    //     if($dateStartRange!=''){
    //         $startDate = $dateStartRange;
    //         $endDate = $dateEndRange ?? $dateStartRange;
    //     }

    //     // checking for current date to update summary or work hour start 
    //     $call_func = false;

    //     $curr_day = Carbon::today()->format('d-m-Y');
    //     $prev_day = Carbon::yesterday()->format('d-m-Y');

    //     $arr_days = [$curr_day,$prev_day];

    //     if(in_array($startDate,$arr_days) || in_array($endDate,$arr_days) ){
    //         $call_func = true;
    //     }

    //     if($call_func == true){
    //         $request = new Request(['id'=>$user->id ]);
    //         app('App\Http\Controllers\Api\DashboardController')->attendanceHoursSummary($request);
    //     }
    //     // end


    //     $detailedAttendances = new Collection;
    //     $allAttendance = AttendanceHoursSummary::where("user_id",$user->id)->where('date','>=', new DateTime($startDate))->where('date','<=', new DateTime($endDate))->get();




    //     //  print $startDate;
    //     //  print $endDate;
    //     //  print $user->id;

    //     // dd( $allAttendanceDetails);


    //     $period = CarbonPeriod::create($startDate,$endDate);

    //     $applied_leave_count = 0;
    //     $approved_leave_count = 0;
    //     $taken_leave_count = 0;


    //     $leave_arr = [
    //         'applied_leave_count' =>  $applied_leave_count,
    //         'approved_leave_count' =>  $approved_leave_count,
    //         'taken_leave_count' =>  $taken_leave_count,
    //     ];

    //     $AlltotalHours =0;
    //     $AllbreakHours = 0;
    //     $AllsessionHours = 0;
    //     $AllrestRoomHours = 0;

    //     // Iterate over the period
    //     foreach ($period as $date) {

    //         /**
    //          * Leave related calculation
    //          */
    //          $start = $date->format('Y-m-d');
    //          $end = $start;

    //          $leaves = Leave::where("user_id",$user_id) //->where('leave_status',2)
    //             ->where(function($query) use ($start, $end)
    //             {
    //                 $query->where('start_date','<=', $start)
    //                       ->Where('end_date','>=', $end);
    //             })
    //             ->get();


    //          foreach($leaves as $leave){

    //             $totalLeave = 0;
    //             foreach($leave->details as $detail){

    //                 if($detail['date'] == $start)
    //                 {
    //                     if($detail['session'] == 'FULL DAY'){
    //                         $totalLeave =  1;
    //                     }else{
    //                         $totalLeave = 0.5;
    //                     }
    //                 }

    //             }

    //             $applied_leave_count += $totalLeave;

    //             if($leave->leave_status == 2){
    //                 $approved_leave_count += $totalLeave;
    //             }

    //             // print $leave->leave_status;
    //             // print $leave->_id;

    //          }

    //          //dd( $applied_leave_count,$approved_leave_count);

    //         /**
    //          * attendance related calculation
    //          */

    //         $attendance_start = Attendance::where('user_id', $user->id)
    //         ->where('date', '>=', new DateTime( $start))
    //                     ->where('date', '<=', new DateTime( $start))
    //                 ->where('shift', 'start')
    //                 ->first();
    //         // dd($attendance_start);
    //         if(!isset($attendance_start['attendance_id']))
    //         {
    //             $allAttendanceDetails = Attendance::where("user_id",$user->id)->where('date','>=', new DateTime($start))->where('date','<=', new DateTime($start))->get();

    //             $totalHours = $allAttendance->where('date', $date)->sum("working_hours");
    //             $breakHours = $allAttendance->where('date', $date)->sum("break_hours");
    //             $sessionHours = $allAttendance->where('date', $date)->sum("session_hours");
    //             $restRoomHours = $allAttendance->where('date', $date)->sum("rest_room_hours");

    //             $attendances = $allAttendanceDetails->where('date', $date);
    //         }
    //         else{
    //             $allAttendanceDetails = Attendance::where('attendance_id', $attendance_start['attendance_id'])
    //             ->get();

    //             $totalHours = $allAttendance->where('date', $date)->sum("working_hours");
    //             $breakHours = $allAttendance->where('date', $date)->sum("break_hours");
    //             $sessionHours = $allAttendance->where('date', $date)->sum("session_hours");
    //             $restRoomHours = $allAttendance->where('date', $date)->sum("rest_room_hours");

    //             // $totalHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("working_hours");
    //             // $breakHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("break_hours");
    //             // $sessionHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("session_hours");
    //             // $restRoomHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("rest_room_hours");


    //             // $attendances = $allAttendanceDetails->where('date', $date);
    //             $attendances = $allAttendanceDetails;
    //         }


    //         // date range wise total hours,break,seassion

    //         $AlltotalHours += $totalHours ;
    //         $AllbreakHours += $breakHours;
    //         $AllsessionHours += $sessionHours;
    //         $AllrestRoomHours += $restRoomHours;


    //         $count = count($attendances);
    //         $key = 0;
    //         $login = null;
    //         $logout = null;
    //         $loginTimeStamp = 0;
    //         foreach($attendances as $attendance){

    //             $loginOutCheck = $attendance->shift ??'';
    //             if ($attendance->type == 'in') {
    //                 if($login == null && $loginOutCheck=='start' ){
    //                     $login = date("h:i A",$attendance->time);
    //                     $loginTimeStamp = $attendance->time;
    //                 }
    //             }

    //             if ($attendance->type == 'out') {
    //                 if($attendance->message == 'Clocking out!' && $loginOutCheck=='over' && $key == ( $count - 1) ){
    //                     $logout = date("h:i A",$attendance->time);
    //                 }
    //             }

    //             $attendance->time = date("h:i A",$attendance->time);

    //             $key++;
    //         }

    //         // this one added to fix the export issue if one night shift user data exported before the next login time
    //         $logout =  $login == null ? null:$logout;

    //         $IsWeekEnd = ($date->format("N") == 6 || $date->format("N") == 7)?'Yes':'No';

    //         $IsHoliday = $this->checkHolidayOrNot($date);

    //         $IsOnLeave = $this->checkIsOnLeave($date, $user->_id);

    //         $IsPresent = 'P';
    //         //$totalHours<MIN_SESSION_HOUR_TIMESTAMP && $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y") && 
    //         //($IsWeekEnd == 'No' && $totalHours>0) || 
    //         if( $login == 'null' ||  $login == null ||  $login=='')
    //         {
    //             $IsPresent = 'A';
    //         }

    //         $session_type = '';
    //         //&& $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y")
    //         if($totalHours>0 && $totalHours>=MIN_SESSION_HOUR_TIMESTAMP && $totalHours<MAX_SESSION_HOUR_TIMESTAMP )
    //         {
    //             $session_type = 'Half Day';
    //         }
    //         elseif($totalHours>=MAX_SESSION_HOUR_TIMESTAMP && $totalHours>0)
    //         {
    //             $session_type = 'Full Day';
    //         }
    //         elseif($totalHours>0){
    //             $session_type = 'Less Than Half Day';
    //         }

    //         // checking for on leave without approve or any leave request

    //         if($IsWeekEnd == 'No' && $IsHoliday == 'No' && $IsPresent == 'A'){
    //             if($session_type == '' || $session_type == 'Less Than Half Day')
    //             {
    //                 $taken_leave_count++;
    //             }
    //             else if($session_type == 'Half Day'){
    //                 $taken_leave_count = $taken_leave_count + 0.5;
    //             }   

    //         }



    //         $shiftDetails = $this->getShiftTypeHelper( $user->_id,$date->format("d-m-Y"));
    //         $shiftType = '';
    //         $shiftTime= '';
    //         $shift_start_time = '';
    //         $isLate = 'No';
    //         if( $shiftDetails['status'] == true){

    //            $shiftType = $shiftDetails['shift_type']??'';

    //             if (isset($shiftDetails['time_slot_start']) && isset($shiftDetails['time_slot_end'])){

    //                 $shiftTime = $shiftDetails['time_slot_start'].'-'.$shiftDetails['time_slot_end'];
    //             }
    //             else{
    //                 $shiftTime = 'Not Found';
    //             }

    //           $shift_start_time = $shiftDetails['time_slot_start']??'';      
    //         }
    //         else{
    //             // fetch the default timeslot and check for late
    //             $shift_start_time = $user->profile->custom_start_time??'';  
    //             $shift_end_time = $user->profile->custom_end_time??'';  

    //             $shiftType =  $user->profile->getShift->name??'';
    //             if ($shift_start_time!='' &&  $shift_end_time!=''){

    //                 $shiftTime = $shift_start_time.'-'.$shift_end_time;
    //             }
    //         }

    //         if($IsPresent == 'P' || $totalHours>0){

    //             $ShiftInTimeStamp = strtotime($date->format("d-m-Y").' '.$shift_start_time.' '.'Asia/kolkata');
    //             $isLate =  ($loginTimeStamp>= ($ShiftInTimeStamp+ $grace_period))?'Yes':'No';

    //         }

    //         $data = [
    //             "day"=>$date->format("l"),
    //             "date"=>$date->format("d/m/Y"),
    //             "work_time"=>$this->secondsToTime($totalHours),
    //             "break_time"=>$this->secondsToTime($breakHours),
    //             "session_time"=>$this->secondsToTime($sessionHours),
    //             "rest_room_time"=>$this->secondsToTime($restRoomHours),
    //             "sessions"=>$attendances,
    //             "login" => $login,
    //             "logout" => $logout,
    //             "count" => $count,
    //             "session_type" => $session_type??'',

    //             "IsPresent" => $IsPresent??'',
    //             "shiftType" => $shiftType??'',
    //             "shiftTime" => $shiftTime??'',
    //             "isLate" => $isLate??'',
    //             "IsHoliday" => $IsHoliday??'',
    //             "IsWeekEnd" => $IsWeekEnd??'',
    //             "IsOnLeave" => $IsOnLeave??'',
    //         ];

    //         $detailedAttendances->push($data);
    //     }

    //     $leave_arr = [
    //         'applied_leave_count' =>  $applied_leave_count,
    //         'approved_leave_count' =>  $approved_leave_count,
    //         'taken_leave_count' =>  $taken_leave_count,
    //     ];


    //     return [
    //         'user' => $user,
    //         'attendance' => $detailedAttendances,
    //         'leave_details' => $leave_arr,
    //         'DateRangewiseAllTotalHours' =>  $this->secondsToTime($AlltotalHours),
    //         'DateRangewiseAllBreakHours' =>  $this->secondsToTime($AllbreakHours),
    //         'DateRangewiseAllsessionHours' =>  $this->secondsToTime($AllsessionHours),
    //     ];

    // }

    /**
     * individual user attendance details
     */
    // public function OneUserAttendanceDetailsForCSV($user, String $dateStartRange, String $dateEndRange, int $grace_period, array $holiday_date_arr,$tenant_id)
    // {

    //     $user_id = $user->_id ?? '';
    //     $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
    //     $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');

    //     if ($dateStartRange != '') {
    //         $startDate = $dateStartRange;
    //         $endDate = $dateEndRange ?? $dateStartRange;
    //     }

    //     // checking for current date to update summary or work hour start 
    //     $call_func = false;

    //     $curr_day = Carbon::today()->format('d-m-Y');
    //     $prev_day = Carbon::yesterday()->format('d-m-Y');

    //     $arr_days = [$curr_day, $prev_day];

    //     if (in_array($startDate, $arr_days) || in_array($endDate, $arr_days)) {
    //         $call_func = true;
    //     }

    //     if ($call_func == true) {
    //         $request = new Request(['id' => $user->id]);
    //         app('App\Http\Controllers\Api\DashboardController')->attendanceHoursSummary($request);
    //     }
    //     // end

    //     $joining_date =  $user->profile->joining_date ?? '';
    //     $joining_date = ($joining_date != 'null' && $joining_date != null && $joining_date != 'undefined' && $joining_date != '') ? $joining_date : '';

    //     if ($joining_date != '') {
    //         $joining_date = Carbon::parse($joining_date); //->format('Y-m-d');;
    //     }

    //     // confirmation date calculation
    //     $confirmation_date =  $user->profile->confirmation_date ?? '';
    //     $confirmation_date = ($confirmation_date != 'null' && $confirmation_date != null && $confirmation_date != 'undefined' && $confirmation_date != '') ? $confirmation_date : '';

    //     if ($confirmation_date != '') {
    //         $confirmation_date = Carbon::parse($confirmation_date); //->format('Y-m-d');     
    //     } else {
    //         $confirmation_date = Carbon::parse($joining_date)->addMonth(6); //->format('Y-m-d');
    //     }

    //     // notice period date calculation
    //     $notice_period_date =  $user->profile->notice_period_start_date ?? '';
    //     $notice_period_date = ($notice_period_date != 'null' && $notice_period_date != null && $notice_period_date != 'undefined' && $notice_period_date != '') ? $notice_period_date : '';
    //     if ($notice_period_date != '') {
    //         $notice_period_date = Carbon::parse($notice_period_date); //->format('Y-m-d');     
    //     } else {
    //     }

    //     $notice_period_end_date =  $user->profile->notice_period_end_date ?? '';
    //     $notice_period_end_date = ($notice_period_end_date != 'null' && $notice_period_end_date != null && $notice_period_end_date != 'undefined' && $notice_period_end_date != '') ? $notice_period_end_date : '';
    //     if ($notice_period_end_date != '') {
    //         $notice_period_end_date = Carbon::parse($notice_period_end_date); //->format('Y-m-d');     
    //     }


    //     $detailedAttendances = new Collection;
    //     // $allAttendance = AttendanceHoursSummary::where("user_id",$user->id)->where('date','>=', new DateTime($startDate))->where('date','<=', new DateTime($endDate))->get();


    //     $period = CarbonPeriod::create($startDate, $endDate);

    //     $applied_leave_count = 0;
    //     $approved_leave_count = 0;
    //     $taken_leave_count = 0;


    //     $startDateNew = Carbon::parse($startDate);
    //     $endDateNew = Carbon::parse($endDate);
    //     $leaves = $user->appliedLeaves ?? [];

    //     $approved_leave_date_arr = [];
    //     $approved_leave_value_arr = [];
    //     $all_leave_date_arr = [];
    //     $all_leave_value_arr = [];

    //     $totalLeave = 0;
    //     foreach ($leaves as $leave) {

    //         foreach ($leave->details as $detail) {

    //             $dateToCheck = Carbon::parse(Carbon::parse($detail['date'])->format('d-m-Y'));

    //             if ($dateToCheck->between($startDateNew, $endDateNew)) {
    //                 if ($detail['session'] == 'FULL DAY') {
    //                     $totalLeave =  1;
    //                 } else {
    //                     $totalLeave = 0.5;
    //                 }

    //                 if ($leave->leave_status == 2) {

    //                     if (!in_array(Carbon::parse($detail['date'])->format('Y-m-d'), $approved_leave_date_arr)) {
    //                         array_push($approved_leave_date_arr, Carbon::parse($detail['date'])->format('Y-m-d'));
    //                         array_push($approved_leave_value_arr, $totalLeave);
    //                     }
    //                 }

    //                 if (!in_array(Carbon::parse($detail['date'])->format('Y-m-d'), $all_leave_date_arr)) {
    //                     array_push($all_leave_date_arr, Carbon::parse($detail['date'])->format('Y-m-d'));
    //                     array_push($all_leave_value_arr, $totalLeave);
    //                 }
    //             }
    //         }
    //     }

    //     $applied_leave_count = count($all_leave_value_arr) > 0 ? array_sum($all_leave_value_arr) : 0;
    //     $approved_leave_count = count($approved_leave_value_arr) > 0 ? array_sum($approved_leave_value_arr) : 0;



    //     $AlltotalHours = 0;
    //     $AllbreakHours = 0;
    //     $AllsessionHours = 0;
    //     $AllrestRoomHours = 0;

    //     // Iterate over the period
    //     foreach ($period as $date) {

    //         /**
    //          * Leave related calculation
    //          */
    //         $start = $date->format('Y-m-d');
    //         $end = $start . "08:00:00";

    //         $isJoiningDate = ($joining_date != '' &&  $joining_date == $date) ? true : false;

    //         /**
    //          * attendance related calculation
    //          */
    //         $start_attendance_details = collect($user->attendanceDetails ?? [])
    //             ->whereIn('date', [new DateTime($start), new DateTime($end)])
    //             //->where('date', '<=', new DateTime( $start))
    //             ->where('shift', 'start')->first();

    //         $login = null;
    //         $logout = null;
    //         $loginTimeStamp = 0;

    //         $attendance_id_start = $start_attendance_details['attendance_id'] ?? '';

    //         $over_attendance_details = collect($user->attendanceDetails ?? [])
    //             ->where('attendance_id', $attendance_id_start)
    //             ->where('shift', 'over')
    //             ->first();

    //         $login = isset($start_attendance_details['time']) ? date("h:i A", $start_attendance_details['time']) : null;
    //         $logout = isset($over_attendance_details['time']) ? date("h:i A", $over_attendance_details['time']) : null;
    //         $loginTimeStamp = isset($start_attendance_details['time']) ? $start_attendance_details['time'] : 0;

    //         if ($login != null &&  $logout == null) {

    //             $attendanceLogoutDetails = Attendance::where('attendance_id', $attendance_id_start)->where('shift', 'over')->first();

    //             if ($attendanceLogoutDetails) {
    //                 $logout = isset($attendanceLogoutDetails->time) ? date("h:i A", $attendanceLogoutDetails->time) : null;
    //             }
    //         }

    //         // this one added to fix the export issue if one night shift user data exported before the next login time
    //         $logout =  $login == null ? null : $logout;

    //         $work_summary_details = collect($user->workSummary ?? [])
    //             ->where('attendance_id', $attendance_id_start)
    //             ->first();

    //         $totalHours     = $work_summary_details['working_hours'] ?? 0;
    //         $breakHours     = $work_summary_details['break_hours'] ?? 0;
    //         $sessionHours   = $work_summary_details['session_hours'] ?? 0;
    //         $restRoomHours  = $work_summary_details['rest_room_hours'] ?? 0;


    //         // $attendance_start = Attendance::where('user_id', $user->id)
    //         // ->where('date', '>=', new DateTime( $start))
    //         //             ->where('date', '<=', new DateTime( $start))
    //         //         ->where('shift', 'start')
    //         //         ->first();
    //         // // dd($attendance_start);
    //         // if(!isset($attendance_start['attendance_id']))
    //         // {
    //         //     $allAttendanceDetails = Attendance::where("user_id",$user->id)->where('date','>=', new DateTime($start))->where('date','<=', new DateTime($start))->get();

    //         //     $totalHours = $allAttendance->where('date', $date)->sum("working_hours");
    //         //     $breakHours = $allAttendance->where('date', $date)->sum("break_hours");
    //         //     $sessionHours = $allAttendance->where('date', $date)->sum("session_hours");
    //         //     $restRoomHours = $allAttendance->where('date', $date)->sum("rest_room_hours");

    //         //     $attendances = $allAttendanceDetails->where('date', $date);
    //         // }
    //         // else{
    //         //     $allAttendanceDetails = Attendance::where('attendance_id', $attendance_start['attendance_id'])
    //         //     ->get();

    //         //     $totalHours = $allAttendance->where('date', $date)->sum("working_hours");
    //         //     $breakHours = $allAttendance->where('date', $date)->sum("break_hours");
    //         //     $sessionHours = $allAttendance->where('date', $date)->sum("session_hours");
    //         //     $restRoomHours = $allAttendance->where('date', $date)->sum("rest_room_hours");

    //         //     // $totalHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("working_hours");
    //         //     // $breakHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("break_hours");
    //         //     // $sessionHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("session_hours");
    //         //     // $restRoomHours = $allAttendance->where('attendance_id', $attendance_start['attendance_id'])->sum("rest_room_hours");


    //         //     // $attendances = $allAttendanceDetails->where('date', $date);
    //         //     $attendances = $allAttendanceDetails;
    //         // }


    //         // date range wise total hours,break,seassion

    //         $AlltotalHours += $totalHours;
    //         $AllbreakHours += $breakHours;
    //         $AllsessionHours += $sessionHours;
    //         $AllrestRoomHours += $restRoomHours;


    //         // $count = count($attendances);
    //         // $key = 0;
    //         // $login = null;
    //         // $logout = null;
    //         // $loginTimeStamp = 0;
    //         // foreach($attendances as $attendance){

    //         //     $loginOutCheck = $attendance->shift ??'';
    //         //     if ($attendance->type == 'in') {
    //         //         if($login == null && $loginOutCheck=='start' ){
    //         //             $login = date("h:i A",$attendance->time);
    //         //             $loginTimeStamp = $attendance->time;
    //         //         }
    //         //     }

    //         //     if ($attendance->type == 'out') {
    //         //         if($attendance->message == 'Clocking out!' && $loginOutCheck=='over' && $key == ( $count - 1) ){
    //         //             $logout = date("h:i A",$attendance->time);
    //         //         }
    //         //     }

    //         //     $attendance->time = date("h:i A",$attendance->time);

    //         //     $key++;
    //         // }

    //         $IsWeekEnd = ($date->format("N") == 6 || $date->format("N") == 7) ? 'Yes' : 'No';

    //         $IsHoliday = in_array($date->format("Y-m-d"), $holiday_date_arr) ? 'Yes' : 'No';

    //         $IsOnLeave = in_array($date->format("Y-m-d"), $approved_leave_date_arr) ? 'Yes' : 'No';

    //         $IsPresent = 'P';
    //         //$totalHours<MIN_SESSION_HOUR_TIMESTAMP && $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y") && 
    //         //($IsWeekEnd == 'No' && $totalHours>0) || 
    //         if ($login == 'null' ||  $login == null ||  $login == '') {
    //             $IsPresent = 'A';
    //         }

    //         $session_type = '';
    //         //&& $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y")
    //         if ($IsPresent == 'P' && $totalHours > 0 && $isJoiningDate == true) {
    //             $session_type = 'Full Day';
    //         } elseif ($totalHours > 0 && $totalHours >= MIN_SESSION_HOUR_TIMESTAMP && $totalHours < MAX_SESSION_HOUR_TIMESTAMP) {
    //             $session_type = 'Half Day';
    //         } elseif ($totalHours >= MAX_SESSION_HOUR_TIMESTAMP && $totalHours > 0) {
    //             $session_type = 'Full Day';
    //         } elseif ($totalHours > 0) {
    //             $session_type = 'Less Than Half Day';
    //         }

    //         // checking for if its an request for ex emp details then it skiped the ulwp or akipped in taken leave from count

    //         $exEmpULWPSklipStatus = 0;
    //         //print "exEmpULWPSklipStatus  check>>".$exEmpULWPSklipStatus;
    //         if ($user->profile->emp_status == 'Notice period') {

    //             if ($notice_period_end_date != '') {
    //                 if ($date > $notice_period_end_date) {
    //                     $exEmpULWPSklipStatus = 1;
    //                     //print 'exEmpULWPSklipStatus!!'.$exEmpULWPSklipStatus;
    //                 }
    //             }
    //         }

    //         // checking for on leave without approve or any leave request and skipped current date if no req on current date
    //         // print "date>>".$date->format('Y-m-d');
    //         // print "IsWeekEnd>>".$IsWeekEnd;
    //         // print "IsHoliday>>".$IsHoliday;
    //         // print "IsPresent>>".$IsPresent;
    //         // print "exEmpULWPSklipStatus>>".$exEmpULWPSklipStatus;
    //         if ($IsWeekEnd == 'No' && $IsHoliday == 'No' && $IsPresent == 'A' && $exEmpULWPSklipStatus == 0) {

    //             //print "enter>>";
    //             $ulwpPass = 1;
    //             if (!in_array(Carbon::now()->format('Y-m-d'), $all_leave_date_arr)) {
    //                 if ($date->format('Y-m-d') == Carbon::now()->format('Y-m-d')) {
    //                     $ulwpPass = 0;
    //                 }
    //             }

    //             //print 'ulwpPass>>>'.$ulwpPass;
    //             if ($ulwpPass == 1 && $joining_date <= $date) {
    //                 // print "enter2";
    //                 // lwp and ulwp measure
    //                 if ($date->format("N") == 1 ||  $date->format("N") == 5) {
    //                     $sat_sun_lwp_status = 0;
    //                     // $confirmation_date,$notice_period_date,$notice_period_end_date
    //                     if ($user->profile->emp_status == 'Notice period') {
    //                         // check for probation and notice

    //                         if ($date >= $notice_period_date || $confirmation_date == '') {
    //                             $sat_sun_lwp_status = 1;
    //                         } elseif ($confirmation_date != '') {

    //                             if ($date < $confirmation_date) {
    //                                 $sat_sun_lwp_status = 1;
    //                             }
    //                         }
    //                     } else {
    //                         //check for probation
    //                         if ($confirmation_date == '') {
    //                             $sat_sun_lwp_status = 1;
    //                         } elseif ($confirmation_date != '') {

    //                             if ($date < $confirmation_date) {
    //                                 $sat_sun_lwp_status = 1;
    //                             }
    //                         }
    //                     }

    //                     if ($sat_sun_lwp_status == 1) {

    //                         if ($date->format("N") == 1) {
    //                             $sat_date =  Carbon::parse($date->format('Y-m-d'))->subDays(2)->format('Y-m-d');
    //                             $sun_date =  Carbon::parse($date->format('Y-m-d'))->subDays(1)->format('Y-m-d');
    //                         } else {
    //                             $sat_date =   Carbon::parse($date->format('Y-m-d'))->addDays(1)->format('Y-m-d');
    //                             $sun_date =   Carbon::parse($date->format('Y-m-d'))->addDays(2)->format('Y-m-d');
    //                         }


    //                         if (!in_array($sat_date, $all_leave_date_arr)) {

    //                             $taken_leave_count         += 1;
    //                             array_push($all_leave_date_arr, $sat_date);
    //                         }

    //                         if (!in_array($sun_date, $all_leave_date_arr)) {

    //                             $taken_leave_count         += 1;
    //                             array_push($all_leave_date_arr, $sun_date);
    //                         }

    //                         // dd($all_leave_date_arr,$taken_leave_count );
    //                         //leave date array 
    //                         //!in_array($date->format('Y-m-d'), $all_leave_date_arr) ? 
    //                         //array_push($all_leave_date_arr,$date->format('Y-m-d')):[];
    //                     }

    //                     // print "+++".$taken_leave_count."   ";
    //                 }

    //                 if (!in_array($date->format('Y-m-d'), $all_leave_date_arr)) {
    //                     $taken_leave_count = $taken_leave_count + 2;
    //                 } else {
    //                     if ($session_type == '' || $session_type == 'Less Than Half Day') {
    //                         $taken_leave_count++;
    //                     } else if ($session_type == 'Half Day') {
    //                         $taken_leave_count = $taken_leave_count + 0.5;
    //                     }
    //                 }

    //                 // print ")))))".$taken_leave_count."   ";
    //             }
    //         }

    //         //print ">>>".$taken_leave_count."   ";

    //         $shiftDetails = collect($user->shiftTimes ?? [])
    //             ->where('shift_date', $date->format("d-m-Y"))
    //             ->first();

    //         $shiftDetails = $this->getShiftTypeHelper($user->_id, $date->format("d-m-Y"));
    //         $shiftType = '';
    //         $shiftTime = '';
    //         $shift_start_time = '';
    //         /*   $isLate = 'No';
    //         if(count($shiftDetails)>0){

    //            $shiftType = $shiftDetails['shift_type']??'';

    //             if (isset($shiftDetails['time_slot_start']) && isset($shiftDetails['time_slot_end'])){

    //                 $shiftTime = $shiftDetails['time_slot_start'].'-'.$shiftDetails['time_slot_end'];
    //             }
    //             else{
    //                 $shiftTime = 'Not Found';
    //             }

    //           $shift_start_time = $shiftDetails['time_slot_start']??'';      
    //         }
    //         else{
    //             // fetch the default timeslot and check for late
    //             $shift_start_time = $user->profile->custom_start_time??'';  
    //             $shift_end_time = $user->profile->custom_end_time??'';  

    //             $shiftType =  $user->profile->getShift->name??'';
    //             if ($shift_start_time!='' &&  $shift_end_time!=''){

    //                 $shiftTime = $shift_start_time.'-'.$shift_end_time;
    //             }
    //         }

    //         if(($IsPresent == 'P' || $totalHours>0) && $isJoiningDate == false){

    //             $ShiftInTimeStamp = strtotime($date->format("d-m-Y").' '.$shift_start_time.' '.'Asia/kolkata');
    //             $isLate =  ($loginTimeStamp>= ($ShiftInTimeStamp+ $grace_period))?'Yes':'No';

    //         } */

    //         $isLate = 'No';
    //         if ($shiftDetails['status'] == true) {

    //             $shiftType = $shiftDetails['shift_type'] ?? '';

    //             if (isset($shiftDetails['time_slot_start']) && isset($shiftDetails['time_slot_end'])) {

    //                 $shiftTime = $shiftDetails['time_slot_start'] . '-' . $shiftDetails['time_slot_end'];
    //             } else {
    //                 $shiftTime = 'Not Found';
    //             }

    //             $shift_start_time = $shiftDetails['time_slot_start'] ?? '';
    //         } else {
    //             // fetch the default timeslot and check for late
    //             $shift_start_time = $user->profile->custom_start_time ?? '';
    //             $shift_end_time = $user->profile->custom_end_time ?? '';

    //             $shiftType =  $user->profile->getShift->name ?? '';
    //             if ($shift_start_time != '' &&  $shift_end_time != '') {

    //                 $shiftTime = $shift_start_time . '-' . $shift_end_time;
    //             }
    //         }

    //         if (($IsPresent == 'P' || $totalHours > 0) && $isJoiningDate == false) {

    //             $ShiftInTimeStamp = strtotime($date->format("d-m-Y") . ' ' . $shift_start_time . ' ' . 'Asia/kolkata');
    //             $isLate =  ($loginTimeStamp >= ($ShiftInTimeStamp + $grace_period)) ? 'Yes' : 'No';
    //         }


    //         $data = [
    //             "day" => $date->format("l"),
    //             "date" => $date->format("d/m/Y"),
    //             "work_time" => $this->secondsToTime($totalHours),
    //             "break_time" => $this->secondsToTime($breakHours),
    //             "session_time" => $this->secondsToTime($sessionHours),
    //             "rest_room_time" => $this->secondsToTime($restRoomHours),
    //             //"sessions"=>$attendances,
    //             "login" => $login,
    //             "logout" => $logout,
    //             //"count" => $count,
    //             "session_type" => $session_type ?? '',

    //             "IsPresent" => $IsPresent ?? '',
    //             "shiftType" => $shiftType ?? '',
    //             "shiftTime" => $shiftTime ?? '',
    //             "isLate" => $isLate ?? '',
    //             "IsHoliday" => $IsHoliday ?? '',
    //             "IsWeekEnd" => $IsWeekEnd ?? '',
    //             "IsOnLeave" => $IsOnLeave ?? '',
    //         ];

    //         $detailedAttendances->push($data);
    //     }

    //     $leave_arr = [
    //         'applied_leave_count' =>  $applied_leave_count,
    //         'approved_leave_count' =>  $approved_leave_count,
    //         'taken_leave_count' =>  $taken_leave_count,
    //     ];

    //     //dd($taken_leave_count);
    //     return [
    //         'user' => $user,
    //         'attendance' => $detailedAttendances,
    //         'leave_details' => $leave_arr,
    //         'DateRangewiseAllTotalHours' =>  $this->secondsToTime($AlltotalHours),
    //         'DateRangewiseAllBreakHours' =>  $this->secondsToTime($AllbreakHours),
    //         'DateRangewiseAllsessionHours' =>  $this->secondsToTime($AllsessionHours),
    //     ];
    // }
    public function OneUserAttendanceDetailsForCSV($user, String $dateStartRange, String $dateEndRange, int $grace_period, array $holiday_date_arr, $tenant_id)
    {
        $user_id = $user->_id ?? '';
        $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
        $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');
        if ($dateStartRange != '') {
            $startDate = $dateStartRange;
            $endDate = $dateEndRange ?? $dateStartRange;
        }
        // checking for current date to update summary or work hour start 
        $call_func = false;
        $curr_day = Carbon::today()->format('d-m-Y');
        $prev_day = Carbon::yesterday()->format('d-m-Y');
        $arr_days = [$curr_day, $prev_day];
        if (in_array($startDate, $arr_days) || in_array($endDate, $arr_days)) {
            $call_func = true;
        }
        if ($call_func == true) {
            $request = new Request(['id' => $user->id]);
            app('App\Http\Controllers\Api\DashboardController')->attendanceHoursSummary($request);
        }
        // end
        $joining_date =  $user->profile->joining_date ?? '';
        $joining_date = ($joining_date != 'null' && $joining_date != null && $joining_date != 'undefined' && $joining_date != '') ? $joining_date : '';
        if ($joining_date != '') {
            $joining_date = Carbon::parse($joining_date);
        }
        $confirmation_date =  $user->profile->confirmation_date ?? '';
        $confirmation_date = ($confirmation_date != 'null' && $confirmation_date != null && $confirmation_date != 'undefined' && $confirmation_date != '') ? $confirmation_date : '';
        if ($confirmation_date != '') {
            $confirmation_date = Carbon::parse($confirmation_date);
        } else {
            $confirmation_date = Carbon::parse($joining_date)->addMonth(6);
        }
        $notice_period_date =  $user->profile->notice_period_start_date ?? '';
        $notice_period_date = ($notice_period_date != 'null' && $notice_period_date != null && $notice_period_date != 'undefined' && $notice_period_date != '') ? $notice_period_date : '';
        if ($notice_period_date != '') {
            $notice_period_date = Carbon::parse($notice_period_date);
        }
        $notice_period_end_date =  $user->profile->notice_period_end_date ?? '';
        $notice_period_end_date = ($notice_period_end_date != 'null' && $notice_period_end_date != null && $notice_period_end_date != 'undefined' && $notice_period_end_date != '') ? $notice_period_end_date : '';
        if ($notice_period_end_date != '') {
            $notice_period_end_date = Carbon::parse($notice_period_end_date);
        }

        // Fetch tenant config for session hours and weekly offs
        $tenantConfig = \App\Models\TenantConfig::where('tenant_id', $tenant_id)->first();
        // Default MIN_SESSION_HOUR_TIMESTAMP in seconds if not found
        $MIN_SESSION_HOUR_TIMESTAMP = 0;
        $MAX_SESSION_HOUR_TIMESTAMP = 0;
        if ($tenantConfig && isset($tenantConfig->config['hours']['session_hours'])) {
            $session_hours = $tenantConfig->config['hours']['session_hours']; // format HH:MM:SS
            $parts = explode(':', $session_hours);
            $MIN_SESSION_HOUR_TIMESTAMP = ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }
        if ($tenantConfig && isset($tenantConfig->config['hours']['working_hours'])) {
            $session_hours = $tenantConfig->config['hours']['working_hours']; // format HH:MM:SS
            $parts = explode(':', $session_hours);
            $MAX_SESSION_HOUR_TIMESTAMP = ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }
        // Set default weekly offs as sat,sun if not found in tenant config
        $weekly_offs = ['sat', 'sun'];
        if ($tenantConfig && isset($tenantConfig->config['weekly_offs'])) {
            $weekly_offs = $tenantConfig->config['weekly_offs']; // e.g. ["sat","sun"]
        }
        $weekly_offs_map = [
            'mon' => 1,
            'tue' => 2,
            'wed' => 3,
            'thu' => 4,
            'fri' => 5,
            'sat' => 6,
            'sun' => 7,
        ];
        $weekly_off_days_numbers = [];
        foreach ($weekly_offs as $day) {
            $day = strtolower($day);
            if (isset($weekly_offs_map[$day])) {
                $weekly_off_days_numbers[] = $weekly_offs_map[$day];
            }
        }

        $detailedAttendances = new Collection;
        $period = CarbonPeriod::create($startDate, $endDate);
        $applied_leave_count = 0;
        $approved_leave_count = 0;
        $taken_leave_count = 0;
        $startDateNew = Carbon::parse($startDate);
        $endDateNew = Carbon::parse($endDate);
        $leaves = $user->appliedLeaves ?? [];
        $approved_leave_date_arr = [];
        $approved_leave_value_arr = [];
        $all_leave_date_arr = [];
        $all_leave_value_arr = [];
        $totalLeave = 0;
        foreach ($leaves as $leave) {
            foreach ($leave->details as $detail) {
                $dateToCheck = Carbon::parse(Carbon::parse($detail['date'])->format('d-m-Y'));
                if ($dateToCheck->between($startDateNew, $endDateNew)) {
                    $totalLeave = ($detail['session'] == 'FULL DAY') ? 1 : 0.5;
                    if ($leave->leave_status == 2) {
                        if (!in_array(Carbon::parse($detail['date'])->format('Y-m-d'), $approved_leave_date_arr)) {
                            array_push($approved_leave_date_arr, Carbon::parse($detail['date'])->format('Y-m-d'));
                            array_push($approved_leave_value_arr, $totalLeave);
                        }
                    }
                    if (!in_array(Carbon::parse($detail['date'])->format('Y-m-d'), $all_leave_date_arr)) {
                        array_push($all_leave_date_arr, Carbon::parse($detail['date'])->format('Y-m-d'));
                        array_push($all_leave_value_arr, $totalLeave);
                    }
                }
            }
        }
        $applied_leave_count = count($all_leave_value_arr) > 0 ? array_sum($all_leave_value_arr) : 0;
        $approved_leave_count = count($approved_leave_value_arr) > 0 ? array_sum($approved_leave_value_arr) : 0;
        $AlltotalHours = 0;
        $AllbreakHours = 0;
        $AllsessionHours = 0;
        $AllrestRoomHours = 0;

        foreach ($period as $date) {
            $start = $date->format('Y-m-d');
            $end = $start . "08:00:00";
            $isJoiningDate = ($joining_date != '' &&  $joining_date == $date) ? true : false;

            $start_attendance_details = collect($user->attendanceDetails ?? [])
                ->whereIn('date', [new DateTime($start), new DateTime($end)])
                ->where('shift', 'start')->first();
            $login = null;
            $logout = null;
            $loginTimeStamp = 0;
            $attendance_id_start = $start_attendance_details['attendance_id'] ?? '';
            $over_attendance_details = collect($user->attendanceDetails ?? [])
                ->where('attendance_id', $attendance_id_start)
                ->where('shift', 'over')
                ->first();
            $login = isset($start_attendance_details['time']) ? date("h:i A", $start_attendance_details['time']) : null;
            $logout = isset($over_attendance_details['time']) ? date("h:i A", $over_attendance_details['time']) : null;
            $loginTimeStamp = isset($start_attendance_details['time']) ? $start_attendance_details['time'] : 0;
            if ($login != null &&  $logout == null) {
                $attendanceLogoutDetails = Attendance::where('attendance_id', $attendance_id_start)->where('shift', 'over')->first();
                if ($attendanceLogoutDetails) {
                    $logout = isset($attendanceLogoutDetails->time) ? date("h:i A", $attendanceLogoutDetails->time) : null;
                }
            }
            $logout =  $login == null ? null : $logout;
            $work_summary_details = collect($user->workSummary ?? [])
                ->where('attendance_id', $attendance_id_start)
                ->first();
            $totalHours     = $work_summary_details['working_hours'] ?? 0;
            $breakHours     = $work_summary_details['break_hours'] ?? 0;
            $sessionHours   = $work_summary_details['session_hours'] ?? 0;
            $restRoomHours  = $work_summary_details['rest_room_hours'] ?? 0;

            $AlltotalHours += $totalHours;
            $AllbreakHours += $breakHours;
            $AllsessionHours += $sessionHours;
            $AllrestRoomHours += $restRoomHours;

            $IsWeekEnd = in_array($date->format("N"), $weekly_off_days_numbers) ? 'Yes' : 'No';
            $IsHoliday = in_array($date->format("Y-m-d"), $holiday_date_arr) ? 'Yes' : 'No';
            $IsOnLeave = in_array($date->format("Y-m-d"), $approved_leave_date_arr) ? 'Yes' : 'No';
            $IsPresent = 'P';
            if ($login == 'null' ||  $login == null ||  $login == '') {
                $IsPresent = 'A';
            }
            $session_type = '';
            if ($IsPresent == 'P' && $totalHours > 0 && $isJoiningDate == true) {
                $session_type = 'Full Day';
            } elseif ($totalHours > 0 && $totalHours >= $MIN_SESSION_HOUR_TIMESTAMP && $totalHours < $MAX_SESSION_HOUR_TIMESTAMP) {
                $session_type = 'Half Day';
            } elseif ($totalHours >= $MAX_SESSION_HOUR_TIMESTAMP && $totalHours > 0) {
                $session_type = 'Full Day';
            } elseif ($totalHours > 0) {
                $session_type = 'Less Than Half Day';
            }
            $exEmpULWPSklipStatus = 0;
            //print "exEmpULWPSklipStatus  check>>".$exEmpULWPSklipStatus;
            if ($user->profile->emp_status == 'Notice period') {

                if ($notice_period_end_date != '') {
                    if ($date > $notice_period_end_date) {
                        $exEmpULWPSklipStatus = 1;
                        //print 'exEmpULWPSklipStatus!!'.$exEmpULWPSklipStatus;
                    }
                }
            }

            // checking for on leave without approve or any leave request and skipped current date if no req on current date
            // print "date>>".$date->format('Y-m-d');
            // print "IsWeekEnd>>".$IsWeekEnd;
            // print "IsHoliday>>".$IsHoliday;
            // print "IsPresent>>".$IsPresent;
            // print "exEmpULWPSklipStatus>>".$exEmpULWPSklipStatus;
            if ($IsWeekEnd == 'No' && $IsHoliday == 'No' && $IsPresent == 'A' && $exEmpULWPSklipStatus == 0) {

                //print "enter>>";
                $ulwpPass = 1;
                if (!in_array(Carbon::now()->format('Y-m-d'), $all_leave_date_arr)) {
                    if ($date->format('Y-m-d') == Carbon::now()->format('Y-m-d')) {
                        $ulwpPass = 0;
                    }
                }

                //print 'ulwpPass>>>'.$ulwpPass;
                if ($ulwpPass == 1 && $joining_date <= $date) {
                    // print "enter2";
                    // lwp and ulwp measure
                    if ($date->format("N") == 1 ||  $date->format("N") == 5) {
                        $sat_sun_lwp_status = 0;
                        // $confirmation_date,$notice_period_date,$notice_period_end_date
                        if ($user->profile->emp_status == 'Notice period') {
                            // check for probation and notice

                            if ($date >= $notice_period_date || $confirmation_date == '') {
                                $sat_sun_lwp_status = 1;
                            } elseif ($confirmation_date != '') {

                                if ($date < $confirmation_date) {
                                    $sat_sun_lwp_status = 1;
                                }
                            }
                        } else {
                            //check for probation
                            if ($confirmation_date == '') {
                                $sat_sun_lwp_status = 1;
                            } elseif ($confirmation_date != '') {

                                if ($date < $confirmation_date) {
                                    $sat_sun_lwp_status = 1;
                                }
                            }
                        }

                        if ($sat_sun_lwp_status == 1) {

                            if ($date->format("N") == 1) {
                                $sat_date =  Carbon::parse($date->format('Y-m-d'))->subDays(2)->format('Y-m-d');
                                $sun_date =  Carbon::parse($date->format('Y-m-d'))->subDays(1)->format('Y-m-d');
                            } else {
                                $sat_date =   Carbon::parse($date->format('Y-m-d'))->addDays(1)->format('Y-m-d');
                                $sun_date =   Carbon::parse($date->format('Y-m-d'))->addDays(2)->format('Y-m-d');
                            }


                            if (!in_array($sat_date, $all_leave_date_arr)) {

                                $taken_leave_count         += 1;
                                array_push($all_leave_date_arr, $sat_date);
                            }

                            if (!in_array($sun_date, $all_leave_date_arr)) {

                                $taken_leave_count         += 1;
                                array_push($all_leave_date_arr, $sun_date);
                            }

                            // dd($all_leave_date_arr,$taken_leave_count );
                            //leave date array 
                            //!in_array($date->format('Y-m-d'), $all_leave_date_arr) ? 
                            //array_push($all_leave_date_arr,$date->format('Y-m-d')):[];
                        }

                        // print "+++".$taken_leave_count."   ";
                    }

                    if (!in_array($date->format('Y-m-d'), $all_leave_date_arr)) {
                        $taken_leave_count = $taken_leave_count + 2;
                    } else {
                        if ($session_type == '' || $session_type == 'Less Than Half Day') {
                            $taken_leave_count++;
                        } else if ($session_type == 'Half Day') {
                            $taken_leave_count = $taken_leave_count + 0.5;
                        }
                    }

                    // print ")))))".$taken_leave_count."   ";
                }
            }

            //print ">>>".$taken_leave_count."   ";

            $shiftDetails = collect($user->shiftTimes ?? [])
                ->where('shift_date', $date->format("d-m-Y"))
                ->first();

            // ... remaining existing calculation logic for exEmpULWPSklipStatus, taken_leave_count etc unchanged

            $shiftDetails = $this->getShiftTypeHelper($user->_id, $date->format("d-m-Y"));
            $shiftType = '';
            $shiftTime = '';
            $shift_start_time = '';
            $isLate = 'No';
            if ($shiftDetails['status'] == true) {
                $shiftType = $shiftDetails['shift_type'] ?? '';
                if (isset($shiftDetails['time_slot_start']) && isset($shiftDetails['time_slot_end'])) {
                    $shiftTime = $shiftDetails['time_slot_start'] . '-' . $shiftDetails['time_slot_end'];
                } else {
                    $shiftTime = 'Not Found';
                }
                $shift_start_time = $shiftDetails['time_slot_start'] ?? '';
            } else {
                $shift_start_time = $user->profile->custom_start_time ?? '';
                $shift_end_time = $user->profile->custom_end_time ?? '';
                $shiftType =  $user->profile->getShift->name ?? '';
                if ($shift_start_time != '' &&  $shift_end_time != '') {
                    $shiftTime = $shift_start_time . '-' . $shift_end_time;
                }
            }
            if (($IsPresent == 'P' || $totalHours > 0) && $isJoiningDate == false) {
                $ShiftInTimeStamp = strtotime($date->format("d-m-Y") . ' ' . $shift_start_time . ' ' . 'Asia/kolkata');
                $isLate =  ($loginTimeStamp >= ($ShiftInTimeStamp + $grace_period)) ? 'Yes' : 'No';
            }
            $data = [
                "day" => $date->format("l"),
                "date" => $date->format("d/m/Y"),
                "work_time" => $this->secondsToTime($totalHours),
                "break_time" => $this->secondsToTime($breakHours),
                "session_time" => $this->secondsToTime($sessionHours),
                "rest_room_time" => $this->secondsToTime($restRoomHours),
                "login" => $login,
                "logout" => $logout,
                "session_type" => $session_type ?? '',
                "IsPresent" => $IsPresent ?? '',
                "shiftType" => $shiftType ?? '',
                "shiftTime" => $shiftTime ?? '',
                "isLate" => $isLate ?? '',
                "IsHoliday" => $IsHoliday ?? '',
                "IsWeekEnd" => $IsWeekEnd ?? '',
                "IsOnLeave" => $IsOnLeave ?? '',
            ];
            $detailedAttendances->push($data);
        }
        $leave_arr = [
            'applied_leave_count' =>  $applied_leave_count,
            'approved_leave_count' =>  $approved_leave_count,
            'taken_leave_count' =>  $taken_leave_count,
        ];
        return [
            'user' => $user,
            'attendance' => $detailedAttendances,
            'leave_details' => $leave_arr,
            'DateRangewiseAllTotalHours' =>  $this->secondsToTime($AlltotalHours),
            'DateRangewiseAllBreakHours' =>  $this->secondsToTime($AllbreakHours),
            'DateRangewiseAllsessionHours' =>  $this->secondsToTime($AllsessionHours),
        ];
    }



    /**
     * individual user attendance details
     */
    // public function OneUserAttendanceDetailsForCSV_old(String $user_id,String $dateStartRange,String $dateEndRange)
    // {

    //     $SettingsData = Settings::first();
    //     $grace_period = $SettingsData->grace_period??15;
    //     $grace_unit = $SettingsData->grace_unit??'m';

    //     if($grace_unit == 'm'){

    //         $grace_period = $grace_period*60;
    //     }
    //     else if($grace_unit == 'h'){
    //         $grace_period = $grace_period*60*60;
    //     }
    //     else{
    //         $grace_period = $grace_period;
    //     }


    //     $user = User::with(['profile','address:user_id,phone'])->find($user_id);
    //     //dd($user->profile->custom_start_time);
    //     //dd($user->profile->reporter);
    //     //dd($user->profile->reporterDetails->first_name);
    //     $startDate = Carbon::now()->startOfWeek()->format('d-m-Y');
    //     $endDate = Carbon::now()->endOfWeek()->format('d-m-Y');

    //     if($dateStartRange!=''){
    //         $startDate = $dateStartRange;
    //         $endDate = $dateEndRange ?? $dateStartRange;
    //     }


    //     $detailedAttendances = new Collection;
    //     $allAttendance = AttendanceHoursSummary::where("user_id",$user->id)->where('date','>=', new DateTime($startDate))->where('date','<=', new DateTime($endDate))->get();
    //     $allAttendanceDetails = Attendance::where("user_id",$user->id)->where('date','>=', new DateTime($startDate))->where('date','<=', new DateTime($endDate))->get();

    //     //  print $startDate;
    //     //  print $endDate;
    //     //  print $user->id;

    //     // dd( $allAttendanceDetails);


    //     $period = CarbonPeriod::create($startDate,$endDate);

    //     $applied_leave_count = 0;
    //     $approved_leave_count = 0;
    //     $taken_leave_count = 0;


    //     $leave_arr = [
    //         'applied_leave_count' =>  $applied_leave_count,
    //         'approved_leave_count' =>  $approved_leave_count,
    //         'taken_leave_count' =>  $taken_leave_count,
    //     ];

    //     $AlltotalHours =0;
    //     $AllbreakHours = 0;
    //     $AllsessionHours = 0;
    //     $AllrestRoomHours = 0;

    //     // Iterate over the period
    //     foreach ($period as $date) {

    //         /**
    //          * Leave related calculation
    //          */
    //          $start = $date->format('Y-m-d');
    //          $end = $start;

    //          $leaves = Leave::where("user_id",$user_id) //->where('leave_status',2)
    //              ->where('start_date','>=', $start)
    //              ->where('end_date','<=', $end)
    //              ->get();


    //          foreach($leaves as $leave){

    //             $totalLeave = 0;
    //             foreach($leave->details as $detail){

    //                 if($detail['date'] == $start)
    //                 {
    //                     if($detail['session'] == 'FULL DAY'){
    //                         $totalLeave =  1;
    //                     }else{
    //                         $totalLeave = 0.5;
    //                     }
    //                 }

    //             }

    //             $applied_leave_count += $totalLeave;

    //             if($leave->leave_status == 2){
    //                 $approved_leave_count += $totalLeave;
    //             }

    //          }



    //         /**
    //          * attendance related calculation
    //          */

    //         $totalHours = $allAttendance->where('date', $date)->sum("working_hours");
    //         $breakHours = $allAttendance->where('date', $date)->sum("break_hours");
    //         $sessionHours = $allAttendance->where('date', $date)->sum("session_hours");
    //         $restRoomHours = $allAttendance->where('date', $date)->sum("rest_room_hours");

    //         // date range wise total hours,break,seassion

    //         $AlltotalHours += $totalHours ;
    //         $AllbreakHours += $breakHours;
    //         $AllsessionHours += $sessionHours;
    //         $AllrestRoomHours += $restRoomHours;

    //         $attendances = $allAttendanceDetails->where('date', $date);
    //         $count = count($attendances);
    //         $key = 0;
    //         $login = null;
    //         $logout = null;
    //         $loginTimeStamp = 0;
    //         foreach($attendances as $attendance){

    //             $loginOutCheck = $attendance->shift ??'';
    //             if ($attendance->type == 'in') {
    //                 if($login == null && $loginOutCheck=='start' ){
    //                     $login = date("h:i A",$attendance->time);
    //                     $loginTimeStamp = $attendance->time;
    //                 }
    //             }

    //             if ($attendance->type == 'out') {
    //                 if($attendance->message == 'Clocking out!' && $loginOutCheck=='over' && $key == ( $count - 1) ){
    //                     $logout = date("h:i A",$attendance->time);
    //                 }
    //             }

    //             $attendance->time = date("h:i A",$attendance->time);

    //             $key++;
    //         }

    //         $IsWeekEnd = ($date->format("N") == 6 || $date->format("N") == 7)?'Yes':'No';

    //         $IsHoliday = $this->checkHolidayOrNot($date);

    //         $IsOnLeave = $this->checkIsOnLeave($date, $user->_id);

    //         $IsPresent = 'P';
    //         //$totalHours<MIN_SESSION_HOUR_TIMESTAMP && $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y") && 
    //         //($IsWeekEnd == 'No' && $totalHours>0) || 
    //         if( $login == 'null' ||  $login == null ||  $login=='')
    //         {
    //             $IsPresent = 'A';
    //         }

    //         $session_type = '';
    //         //&& $date->format("d/m/Y")!=Carbon::now()->format("d/m/Y")
    //         if($totalHours>0 && $totalHours>=MIN_SESSION_HOUR_TIMESTAMP && $totalHours<MAX_SESSION_HOUR_TIMESTAMP )
    //         {
    //             $session_type = 'Half Day';
    //         }
    //         elseif($totalHours>=MAX_SESSION_HOUR_TIMESTAMP && $totalHours>0)
    //         {
    //             $session_type = 'Full Day';
    //         }
    //         elseif($totalHours>0){
    //             $session_type = 'Less Than Half Day';
    //         }

    //         // checking for on leave without approve or any leave request

    //         if($IsWeekEnd == 'No' && $IsHoliday == 'No' && $IsPresent == 'A'){
    //             if($session_type == '' ||  $session_type = 'Less Than Half Day')
    //             {
    //                 $taken_leave_count++;
    //             }
    //             else if($session_type == 'Half Day'){
    //                 $taken_leave_count = $taken_leave_count + 0.5;
    //             }   

    //         }



    //         $shiftDetails = $this->getShiftTypeHelper( $user->_id,$date->format("d-m-Y"));
    //         $shiftType = '';
    //         $shiftTime= '';
    //         $shift_start_time = '';
    //         $isLate = 'No';
    //         if( $shiftDetails['status'] == true){

    //            $shiftType = $shiftDetails['shift_type']??'';

    //             if (isset($shiftDetails['time_slot_start']) && isset($shiftDetails['time_slot_end'])){

    //                 $shiftTime = $shiftDetails['time_slot_start'].'-'.$shiftDetails['time_slot_end'];
    //             }
    //             else{
    //                 $shiftTime = 'Not Found';
    //             }

    //           $shift_start_time = $shiftDetails['time_slot_start']??'';      
    //         }
    //         else{
    //             // fetch the default timeslot and check for late
    //             $shift_start_time = $user->profile->custom_start_time??'';  
    //             $shift_end_time = $user->profile->custom_end_time??'';  

    //             $shiftType =  $user->profile->getShift->name??'';
    //             if ($shift_start_time!='' &&  $shift_end_time!=''){

    //                 $shiftTime = $shift_start_time.'-'.$shift_end_time;
    //             }
    //         }

    //         if($IsPresent == 'P' || $totalHours>0){

    //             $ShiftInTimeStamp = strtotime($date->format("d-m-Y").' '.$shift_start_time.' '.'Asia/kolkata');
    //             $isLate =  ($loginTimeStamp>= ($ShiftInTimeStamp+$grace_period))?'Yes':'No';

    //         }

    //         $data = [
    //             "day"=>$date->format("l"),
    //             "date"=>$date->format("d/m/Y"),
    //             "work_time"=>$this->secondsToTime($totalHours),
    //             "break_time"=>$this->secondsToTime($breakHours),
    //             "session_time"=>$this->secondsToTime($sessionHours),
    //             "rest_room_time"=>$this->secondsToTime($restRoomHours),
    //             "sessions"=>$attendances,
    //             "login" => $login,
    //             "logout" => $logout,
    //             "count" => $count,
    //             "session_type" => $session_type??'',

    //             "IsPresent" => $IsPresent??'',
    //             "shiftType" => $shiftType??'',
    //             "shiftTime" => $shiftTime??'',
    //             "isLate" => $isLate??'',
    //             "IsHoliday" => $IsHoliday??'',
    //             "IsWeekEnd" => $IsWeekEnd??'',
    //             "IsOnLeave" => $IsOnLeave??'',
    //         ];

    //         $detailedAttendances->push($data);
    //     }

    //     $leave_arr = [
    //         'applied_leave_count' =>  $applied_leave_count,
    //         'approved_leave_count' =>  $approved_leave_count,
    //         'taken_leave_count' =>  $taken_leave_count,
    //     ];


    //     return [
    //         'user' => $user,
    //         'attendance' => $detailedAttendances,
    //         'leave_details' => $leave_arr,
    //         'DateRangewiseAllTotalHours' =>  $this->secondsToTime($AlltotalHours),
    //         'DateRangewiseAllBreakHours' =>  $this->secondsToTime($AllbreakHours),
    //         'DateRangewiseAllsessionHours' =>  $this->secondsToTime($AllsessionHours),
    //     ];

    // }


    /**
     * 
     * function that return header array for xls or csv expor report
     */

    public function headerListForCSV_XLS_export($startDate, $endDate, $variable_headers_list, $tenant_id)
    {

        $return_arr =  [
            'Klizo Id',
            'First Name',
            'Last Name',
            'Designation',
            'Work Shift',
            'Shift Time',
            'Reporter',
            'Applied Leaves',
            'Approved Leaves',
            'Taken Leaves',
            'Total Session Time',
            'Total Work Time',
            'Total Break Time',

        ];

        $fixed_col_length = count($return_arr);

        if (count($variable_headers_list) == 0) {
            $iterate_arr = [
                //'Date',
                // 'Day',
                'Login Time',
                'Logout Time',
                //'Shift Type',
                //'Shift Time',
                //'IsPresent',
                //'IsLate',
                //'Session Type',
                'Session Time',
                'Work Time',
                'Break Time',
                //'IsHoliday',
                //'IsWeekEnd',
                'IsOnLeave'
            ];
        } else {
            $iterate_arr = $variable_headers_list;
        }


        $variable_col_length = count($iterate_arr);

        $period = CarbonPeriod::create($startDate, $endDate);

        $string_weekend_holiday = 'Date';
        $arr_pos_weekend_holiday = [];
        // Iterate over the period
        // foreach ($period as $date) {

        //     $IsWeekEnd = ($date->format("N") == 6 || $date->format("N") == 7) ? 'Yes' : 'No';
        //     $IsHoliday = $this->checkHolidayOrNot($date, $tenant_id);

        //     if ($IsWeekEnd == 'Yes' || $IsHoliday == 'Yes') {
        //         array_push($arr_pos_weekend_holiday, count($return_arr));
        //         array_push($return_arr, $string_weekend_holiday . '(' . Carbon::parse($date)->format("F d,Y") . ')');
        //     } else {

        //         for ($i = 0; $i < count($iterate_arr); $i++) {
        //             array_push($return_arr, $iterate_arr[$i] . '(' . Carbon::parse($date)->format("F d,Y") . ')');
        //         }
        //     }
        // }
        foreach ($period as $date) {
            $holidayWeekendCheck = $this->checkHolidayOrWeekOff($date, $tenant_id);
            $isWeekEnd = $holidayWeekendCheck['isWeekEnd'];
            $isHoliday = $holidayWeekendCheck['isHoliday'];

            if ($isWeekEnd == 'Yes' || $isHoliday == 'Yes') {
                array_push($arr_pos_weekend_holiday, count($return_arr));
                array_push($return_arr, $string_weekend_holiday . '(' . $date->format("F d,Y") . ')');
            } else {
                foreach ($iterate_arr as $header) {
                    array_push($return_arr, $header . '(' . $date->format("F d,Y") . ')');
                }
            }
        }


        $Arr = [
            'fixed_col_length'          => $fixed_col_length,
            'variable_col_length'       => $variable_col_length,
            'col_array_length'          => count($return_arr),
            'col_array'                 => $return_arr,
            'variable_col'              => $iterate_arr ?? [],
            'arr_pos_weekend_holiday'   => $arr_pos_weekend_holiday
        ];

        return $Arr;
    }
    public function checkHolidayOrWeekOff(Carbon $date, $tenantId)
    {
        // ✅ Weekly Off check
        $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
        $weeklyOffs   = $tenantConfig->config['weekly_offs'] ?? [];
        $day          = strtolower($date->format("D")); // mon, tue, wed...
        $isWeekEnd    = in_array($day, $weeklyOffs) ? 'Yes' : 'No';

        // ✅ Holiday check
        $holidaysExistCount = Holiday::where('start_date', '<=', $date->format("Y-m-d"))
            ->where('end_date', '>=', $date->format("Y-m-d"))
            ->where('status', true)
            ->where('tenant_id', $tenantId)
            ->count();
        $isHoliday = $holidaysExistCount > 0 ? 'Yes' : 'No';

        return [
            'isWeekEnd' => $isWeekEnd,
            'isHoliday' => $isHoliday,
        ];
    }


    //  public function headerListForFlagCSV_XLS_export($startDate,$endDate,$variable_headers_list){

    //     $return_arr =  [
    //         'Date',
    //         'Member Name',
    //         'Topic',
    //         'Details',


    //     ];

    //     $fixed_col_length = count($return_arr);

    //     if(count($variable_headers_list) == 0)
    //     {
    //         $iterate_arr = [
    //             'Date',
    //             'Member Name',
    //             'Topic',
    //             'Details',
    //         ];
    //     }
    //     else{
    //         $iterate_arr = $variable_headers_list;
    //     }


    //     $variable_col_length = count( $iterate_arr);

    //     $period = CarbonPeriod::create($startDate,$endDate);



    //     $Arr = [
    //                 'fixed_col_length'          => $fixed_col_length,
    //                 'variable_col_length'       => $variable_col_length,
    //                 'col_array_length'          => count($return_arr),
    //                 'col_array'                 => $return_arr,
    //                 'variable_col'              => $iterate_arr??[],
    //             ];

    //     return $Arr;

    //  }


    /**
     * not being used is replaced by attendanceHoursSummary in dashboardcontroller
     * update attendance work summary by attendance_id
     */

    public function updateWorkSummaryByAttendanceIdForOnlyPastClockOutUser($attendance_id)
    {

        if (Auth::user()->role_id > 3) {
            return ['status' => false, 'message' => 'You does not have access to update summary details!'];
        }

        $attendances    =    Attendance::where('attendance_id', $attendance_id)->get();

        $count = count($attendances);

        if ($count == 0) {
            return ['status' => false, 'message' => 'No attendance data found!'];
        }
        $attendance_id  = null;
        $attendance_start_date = '';
        $start_timestamp = 0;
        $break_start_timestamp_arr = [];
        $break_end_or_back_timestamp_arr = [];
        $over_timestamp = 0;
        $user_id = '';

        foreach ($attendances as $iterate => $attendance) {

            $attendance_id = $attendance->attendance_id;
            $attendance_timestamp = $attendance->time;
            $sessionStartDate = $attendance->date;
            $shift = $attendance->shift ?? '';
            $type = $attendance->type ?? '';
            $user_id = $attendance->user_id ?? '';

            if ($shift == 'start' && $type == 'in') {
                $start_timestamp = $attendance_timestamp;
                $attendance_start_date = $sessionStartDate;
            } else if ($shift == 'ongoing' && $type == 'out') {
                array_push($break_start_timestamp_arr, $attendance_timestamp);
            } else if ($shift == 'ongoing' && $type == 'in') {
                array_push($break_end_or_back_timestamp_arr, $attendance_timestamp);
            } else if ($shift == 'over' && $type == 'out') {
                $over_timestamp = $attendance_timestamp;
            }
        }

        $total_session_time = 0;
        $total_work_time = 0;
        $total_break_time = 0;

        if ($start_timestamp == 0) {
            return ['status' => false, 'message' => 'Session was not started or start date not found due to old data!'];
        }

        if ($over_timestamp == 0) {
            return ['status' => false, 'message' => 'Session was not over'];
        }

        //calculate total session time
        $total_session_time = $over_timestamp - $start_timestamp;

        //calculate total total break time

        sort($break_start_timestamp_arr);
        sort($break_end_or_back_timestamp_arr);

        $total_work_time = 0;
        $total_break_time = 0;

        if (count($break_start_timestamp_arr) == 0) {
            $total_work_time =  $total_session_time;
            $total_break_time = 0;
        } else if (count($break_start_timestamp_arr) > 0 && count($break_end_or_back_timestamp_arr) < count($break_start_timestamp_arr)) {
            // return [ 'status'=>false,'message'=>'Session was not over and user took break but not back'];

            for ($i = 0; $i < count($break_start_timestamp_arr); $i++) {
                if (isset($break_end_or_back_timestamp_arr[$i])) {

                    $total_break_time += $break_end_or_back_timestamp_arr[$i] - $break_start_timestamp_arr[$i];
                } else {
                    $total_break_time += $over_timestamp - $break_start_timestamp_arr[$i];
                }
            }

            $total_work_time = $total_session_time - $total_break_time;
        } else {

            if (count($break_start_timestamp_arr) != count($break_end_or_back_timestamp_arr)) {
                return ['status' => false, 'message' => 'Session was not over and user took break but not back or someting missing'];
            }

            for ($i = 0; $i < count($break_start_timestamp_arr); $i++) {
                $total_break_time += $break_end_or_back_timestamp_arr[$i] - $break_start_timestamp_arr[$i];
            }

            $total_work_time = $total_session_time - $total_break_time;
        }

        //update or create AttendanceHoursSummary
        $updateSummary = AttendanceHoursSummary::updateOrCreate(
            [
                'attendance_id' =>  $attendance_id,
            ],
            [
                "user_id" => $user_id,
                "date" =>  $attendance_start_date,
                "session_hours" =>  $total_session_time,
                "working_hours" =>  $total_work_time,
                "break_hours" => $total_break_time,
                "status" => true,
                "modified_status" => true,
                "modified_by" => Auth::user()->id
            ]
        );


        if ($updateSummary != null) {
            return ['status' => true, 'message' => 'work summary updated'];
        }

        return ['status' => false, 'message' => 'work summary not updated'];
    }

    /**
     * send mail for autologout  for users
     */

    public function sendAutoLogoutNotificationMailForUser($user, $login_date)
    {


        $email_template = 'emails.auto-logout-email-users'; //:'emails.auto-logout-email-management';
        $company_logo = HOST_URL . '/images/logo.png';

        $sender_email = AUTO_LOGOUT_EMAIL;
        $receiver_email = $user->email;

        $login_date = Carbon::parse($login_date)->format('d-m-Y');

        $sub = "Auto Logout Reminder for the date:" . $login_date;
        $data_arr = array(
            'name' => $user->first_name . " " . $user->last_name,
            'attendance_link' => HOST_URL . '/member-attendance-lists',
            'company_logo' =>   $company_logo,
            'login_date' => $login_date
        );


        //dd($email_template,$sender_email, $receiver_email,$sub,$data_arr);
        $res = Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email, $sub) {
            $message->from($sender_email);
            $message->subject($sub);
            $message->to($receiver_email);
        });
    }

    /**
     *  send mail for autologout  for management
     */
    public function sendAutoLogoutNotificationMailForManagement($autoLogoutUsers, $login_date, $superiors_all)
    {

        $email_template = 'emails.auto-logout-email-management';
        $company_logo = HOST_URL . '/images/logo.png';

        $sender_email = AUTO_LOGOUT_EMAIL;

        foreach ($superiors_all as $user) {
            $receiver_email = $user->email;

            $sub = "Auto Logout Reminder with user list for the date:" . $login_date;

            $formated_date = Carbon::parse($login_date)->format('d-m-Y');
            $data_arr = array(
                'name' => $user->first_name . " " . $user->last_name,
                'attendance_link' => HOST_URL . '/attendance-list-details',
                'company_logo' =>   $company_logo,
                'login_date' => $login_date,
                'formated_date' => $formated_date,
                'autoLogoutUsers' => $autoLogoutUsers
            );


            // dd($data_arr);
            Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email, $sub) {
                $message->from($sender_email);
                $message->subject($sub);
                $message->to($receiver_email);
            });
        }
    }


    /**
     * 
     * function that return header array for xls or csv expor report
     */

    public function resultDataWithColorMarkedForCSV_XLS_export_original($startDate, $endDate, $user_id, $col_array, $fixed_col_length, $variable_col_length, $variable_col_name_arr, $arr_pos_weekend_holiday)
    {

        //set_time_limit(180);


        $mark_work_time_row_array = [];
        $mark_work_time_col_array = [];

        $mark_late_row_array = [];
        $mark_late_col_array = [];


        // result data

        $user = Auth::user();
        $employees = [];
        if ($user_id == null || $user_id == '') {
            $employees =  User::with(['profile', 'address:user_id,phone'])->where("role_id", '!=', 1)->where(function ($query) use ($user) {

                if (Auth::user()->role_id == 4) {
                    $userIds = Employee::where("reporter", $user->id)->pluck('user_id')->toArray();
                    $query->whereHas('profile', function ($query) use ($user) {
                        $query->where("reporter", $user->id)->orWhere("user_id", $user->id);
                    });
                }
                if (Auth::user()->role_id == 5) {
                    $query->whereHas('profile', function ($query) use ($user) {
                        $query->where("user_id", $user->id);
                    });
                }
            })
                ->where("is_active", true)->orderBy("first_name")->get();
        } else {
            $employees =  User::with(['profile', 'address:user_id,phone'])->where("role_id", '!=', 1)->where('_id', $user_id)
                ->orderBy("first_name")->get();
        }

        $SettingsData = Settings::first();
        $grace_period = $SettingsData->grace_period ?? 15;
        $grace_unit = $SettingsData->grace_unit ?? 'm';

        if ($grace_unit == 'm') {

            $grace_period = $grace_period * 60;
        } else if ($grace_unit == 'h') {
            $grace_period = $grace_period * 60 * 60;
        } else {
            $grace_period = $grace_period;
        }

        $employees = (count($employees) == 0) ? ['_id' => ($user_id ?? '')] : $employees;
        $result = array();
        $i = 0;
        foreach ($employees as $employee) {

            $user_id = $employee->_id ?? '';

            if ($user_id == '') {
                return 'No User Found!';
            }
            $records = [];
            $records = $this->OneUserAttendanceDetailsForCSV($employee, $startDate, $endDate, $grace_period, [],$user->tenant_id);

            $reporter_name = '';
            $joining_date = '';
            $designation_name = '';
            $EMPID = '';

            $applied_leave_count = 0;
            $approved_leave_count = 0;
            $taken_leave_count = 0;



            if (isset($records['user']->profile)) {

                if (isset($records['user']->profile->reporterDetails)) {
                    $reporter_name = $records['user']->profile->reporterDetails->first_name ?? '' . ' ' . $records['user']->profile->reporterDetails->last_name ?? '';
                }

                if (isset($records['user']->profile->joining_date) && $records['user']->profile->joining_date != 'null' && $records['user']->profile->joining_date != 'undefined' && $records['user']->profile->joining_date != null) {
                    $joining_date = $records['user']->profile->joining_date ?? '';

                    $joining_date = \Carbon\Carbon::parse($joining_date)->format('d/m/Y');
                }

                if (isset($records['user']->profile->getDesignation)) {
                    $designation_name = $records['user']->profile->getDesignation->name ?? '';
                }

                if (isset($records['user']->profile->emp_id)) {
                    $EMPID = $records['user']->profile->emp_id ?? '';
                }

                // fetch the default timeslot and check for late
                $shift_start_time = '';
                $shift_end_time = '';
                if (isset($records['user']->profile->custom_start_time)) {
                    $shift_start_time = $records['user']->profile->custom_start_time ?? '';
                }
                if (isset($records['user']->profile->custom_end_time)) {
                    $shift_end_time = $records['user']->profile->custom_end_time ?? '';
                }
                $shiftTime = '';
                if ($shift_start_time != '' &&  $shift_end_time != '') {

                    $shiftTime = $shift_start_time . '-' . $shift_end_time;
                }
                $shiftType = '';
                if (isset($records['user']->profile->getShift)) {
                    $shiftType = $records['user']->profile->getShift->name ?? '';
                }
            }


            $user_phone_no = '';

            if (isset($records['user']->address)) {

                if (isset($records['user']->address->phone)) {
                    $user_phone_no = str_replace(".", "-", $records['user']->address->phone ?? '') ?? '';
                }
            }



            if (isset($records['leave_details'])) {

                if (isset($records['leave_details']['applied_leave_count'])) {
                    $applied_leave_count = $records['leave_details']['applied_leave_count'] ?? 0;
                }

                if (isset($records['leave_details']['approved_leave_count'])) {
                    $approved_leave_count = $records['leave_details']['approved_leave_count'] ?? 0;
                }

                if (isset($records['leave_details']['taken_leave_count'])) {
                    $taken_leave_count = $records['leave_details']['taken_leave_count'] ?? 0;
                }
            }

            $result[$i] = array(

                $EMPID,
                $records['user']->first_name ?? '',
                $records['user']->last_name ?? '',
                $designation_name,
                $shiftType,
                $shiftTime,
                $reporter_name,

                $applied_leave_count . '',
                $approved_leave_count . '',
                $taken_leave_count . '',

                $records['DateRangewiseAllsessionHours'] ?? '',
                $records['DateRangewiseAllTotalHours'] ?? '',
                $records['DateRangewiseAllBreakHours'] ?? '',


            );


            $col = 0;
            foreach ($records['attendance'] as $dateWiseItem) {


                // check for holiday and weekends
                $isHoliday     = $dateWiseItem['IsHoliday'] ?? '';
                $isWeekends    = $dateWiseItem['IsWeekEnd'] ?? '';
                $loginTime     = $dateWiseItem['login'] ?? '';
                $session_type  = $dateWiseItem['session_type'] ?? '';

                if ($isHoliday == 'Yes' || $isWeekends == 'Yes') {
                    if ($loginTime != null &&  $loginTime != '') {
                        array_push($result[$i], 'Present');  //.'['.$session_type .']'
                    } elseif ($isHoliday == 'Yes') {
                        array_push($result[$i], 'CO. OFF');
                    } elseif ($isWeekends == 'Yes') {
                        array_push($result[$i], 'W.O');
                    } else {
                        array_push($result[$i], 'N/A');
                    }
                } else {
                    // check col exist 

                    if (count($variable_col_name_arr) > 0) {
                        if (in_array("Login Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['login'] ?? '');
                        }
                        if (in_array("Logout Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['logout'] ?? '');
                        }
                        if (in_array("Session Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['session_time'] ?? '');
                        }
                        if (in_array("Work Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['work_time'] ?? '');
                        }
                        if (in_array("Break Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['break_time'] ?? '');
                        }
                        if (in_array("IsOnLeave", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['IsOnLeave'] ?? '');
                        }
                    } else {
                        array_push(
                            $result[$i],
                            // $dateWiseItem['date']??'',
                            // $dateWiseItem['day']??'',
                            $dateWiseItem['login'] ?? '',
                            $dateWiseItem['logout'] ?? '',
                            //$dateWiseItem['shiftType']??'',
                            // $dateWiseItem['shiftTime']??'',
                            // $dateWiseItem['IsPresent']??'',
                            //$dateWiseItem['isLate']??'',
                            // $dateWiseItem['session_type']??'',

                            $dateWiseItem['session_time'] ?? '',
                            $dateWiseItem['work_time'] ?? '',
                            $dateWiseItem['break_time'] ?? '',

                            //$dateWiseItem['IsHoliday']??'',
                            //$dateWiseItem['IsWeekEnd']??'',
                            $dateWiseItem['IsOnLeave'] ?? ''
                        );
                    }

                    if (in_array("Login Time", $variable_col_name_arr)) {
                        if ($dateWiseItem['isLate'] == 'Yes') {
                            array_push($mark_late_row_array, $i + 2);
                            array_push($mark_late_col_array, $col);
                        }
                    }

                    if (in_array("Work Time", $variable_col_name_arr)) {
                        if ($dateWiseItem['session_type'] == 'Half Day' || $dateWiseItem['session_type'] == 'Less Than Half Day') {
                            array_push($mark_work_time_row_array, $i + 2);
                            array_push($mark_work_time_col_array, $col);
                        }
                    }
                }

                $col++;
            }

            $i++;
        }

        return [
            'result' => $result,
            'mark_work_time_row_array' => $mark_work_time_row_array,
            'mark_work_time_col_array' => $mark_work_time_col_array,
            'mark_late_row_array' => $mark_late_row_array,
            'mark_late_col_array' => $mark_late_col_array

        ];
    }

    // public function resultDataWithColorMarkedForCSV_XLS_export($startDate, $endDate, $user_id, $col_array, $fixed_col_length, $variable_col_length, $variable_col_name_arr, $arr_pos_weekend_holiday, $searchData, $filterShiftType, $tenantid)
    // {

    //     $tenant_id = Auth::user()->tenant_id;
    //     set_time_limit(180);

    //     $mark_work_time_row_array = [];
    //     $mark_work_time_col_array = [];

    //     $mark_late_row_array = [];
    //     $mark_late_col_array = [];

    //     $mark_weekoff_holiday_row_array = [];
    //     $mark_weekoff_holiday_col_array = [];

    //     $carbon_start_date = Carbon::parse($startDate)->format("Y-m-d");
    //     $carbon_end_date = Carbon::parse($endDate)->format("Y-m-d");

    //     $holidays = Holiday::where('status', true)->where($tenant_id, $tenantid)->get();

    //     $holidaysCount = 0;
    //     $holiday_arr = [];
    //     $holiday_date_arr = [];
    //     foreach ($holidays as $holiday) {
    //         if (Carbon::parse($holiday->start_date)->lessThanOrEqualTo(Carbon::parse($carbon_end_date)->addHours(23)->addMinutes(59)) && Carbon::parse($holiday->end_date)->greaterThanOrEqualTo(Carbon::parse($carbon_start_date))) {
    //             $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
    //             // Iterate over the period
    //             foreach ($period as $dateItem) {

    //                 array_push($holiday_arr, new DateTime($dateItem->format('Y-m-d')));
    //                 array_push($holiday_date_arr, $dateItem->format('Y-m-d'));
    //                 $holidaysCount++;
    //             }
    //         }
    //     }


    //     //search data

    //     if ($searchData != null) {
    //         $search = preg_replace('/\s\s+/', ' ', $searchData);
    //         $search = trim($search);
    //         $search_arr = [];
    //         if ($search != '') {
    //             $search_arr = explode(" ", $search);
    //         }

    //         $first_name = '';
    //         $last_name = '';

    //         if (count($search_arr) > 2) {

    //             $first_name = $search_arr[0] . ' ' . $search_arr[1];
    //             for ($i = 2; $i < count($search_arr); $i++) {
    //                 $last_name = $search_arr[$i] . ' ';
    //             }
    //         } else if (count($search_arr) == 2) {
    //             $first_name = $search_arr[0];
    //             $last_name = $search_arr[1];
    //         } else if (count($search_arr) == 1) {
    //             $first_name =  $last_name = $search_arr[0];
    //         }

    //         $first_name = trim($first_name);
    //         $last_name = trim($last_name);
    //     } else {
    //         $first_name = $last_name = null;
    //         $search_arr = [];
    //     }

    //     $shiftTypeStatus = [1, 2];
    //     if ($filterShiftType != '') {
    //         $shiftTypeStatus = array_map('intval', json_decode($filterShiftType));
    //     }

    //     $ShiftTypeCount = ShiftType::count();


    //     // result data

    //     $user = Auth::user();
    //     $employees = [];

    //     // return $searchData;


    //     $employees =  User::with(
    //         [
    //             'profile',
    //             'address:user_id,phone',
    //             'leaveBalance',
    //             'approvedLeaves' =>
    //             function ($query) use ($carbon_start_date, $carbon_end_date) {
    //                 $query->where('details.date', '>=', $carbon_start_date)
    //                     ->where('details.date', '<=', $carbon_end_date)
    //                     ->where('leave_status', 2);
    //             },
    //             'appliedLeaves' =>
    //             function ($query) use ($carbon_start_date, $carbon_end_date) {
    //                 $query->where('details.date', '>=', $carbon_start_date)
    //                     ->where('details.date', '<=', $carbon_end_date);
    //             },
    //             'attendanceDetails' =>
    //             function ($query) use ($carbon_start_date, $carbon_end_date) {
    //                 $query->whereBetween('date', [new DateTime($carbon_start_date), new DateTime($carbon_end_date . "08:00:00")])
    //                     ->where(function ($query) {
    //                         $query->where(function ($q) {
    //                             $q->where('type', 'in')
    //                                 ->where('shift', 'start');
    //                         })
    //                             ->orWhere(function ($q) {
    //                                 $q->where('type', 'out')
    //                                     ->where('shift', 'over');
    //                             });
    //                     });
    //             },
    //             'shiftTimes' =>
    //             function ($query) use ($carbon_start_date, $carbon_end_date) {
    //                 $query->where('shift_date', '>=', Carbon::parse($carbon_start_date)->format("d-m-Y"))
    //                     ->where('shift_date', '<=', Carbon::parse($carbon_end_date)->format("d-m-Y"));
    //             },
    //             'workSummary' =>
    //             function ($query) use ($carbon_start_date, $carbon_end_date) {
    //                 $query->whereBetween('date', [new DateTime($carbon_start_date), new DateTime($carbon_end_date . "08:00:00")]);
    //             }

    //         ]
    //     )
    //         ->where("role_id", '!=', 1)
    //         ->where(function ($query) use ($user, $user_id, $first_name, $last_name, $searchData, $search_arr, $shiftTypeStatus, $ShiftTypeCount) {

    //             if ($user_id != null && $user_id != '') {
    //                 $query->where("_id", $user_id);
    //             } else {

    //                 if ($user->hasPermission('_reporter')) {
    //                     $userIds = Employee::where("reporter", $user->id)->pluck('user_id')->toArray();
    //                     $query->whereHas('profile', function ($query) use ($user) {
    //                         $query->where("reporter", $user->id)->orWhere("user_id", $user->id);
    //                     });
    //                 }
    //                 if (!$user->hasPermission('_reporter')) {
    //                     $query->whereHas('profile', function ($query) use ($user) {
    //                         $query->where("user_id", $user->id);
    //                     });
    //                 }
    //             }

    //             if (count($shiftTypeStatus) < $ShiftTypeCount && count($shiftTypeStatus) > 0) {
    //                 $query->whereHas('profile', function ($query1) use ($shiftTypeStatus) {
    //                     $query1->whereIn("shift", $shiftTypeStatus);
    //                 });
    //             }

    //             if ($searchData != "" && $searchData != null && $searchData != 'null') {
    //                 if (count($search_arr) >= 2) {
    //                     $query->where("first_name", "like", "{$first_name}%")
    //                         ->where("last_name", "like", "{$last_name}%");
    //                 } else if ($first_name != '' && $last_name != '' &&  $first_name != null && $last_name != null) {
    //                     $query->where(function ($query) use ($first_name, $last_name) {
    //                         $query->where("first_name", "like", "{$first_name}%")
    //                             ->orWhere("last_name", "like", "{$last_name}%");
    //                     });
    //                 } else {
    //                 }
    //             }
    //         })
    //         ->where("is_active", true)->orderBy("first_name")->get();
    //     $SettingsData = Settings::first();
    //     $grace_period = $SettingsData->grace_period ?? 15;
    //     $grace_unit = $SettingsData->grace_unit ?? 'm';

    //     if ($grace_unit == 'm') {

    //         $grace_period = $grace_period * 60;
    //     } else if ($grace_unit == 'h') {
    //         $grace_period = $grace_period * 60 * 60;
    //     } else {
    //         $grace_period = $grace_period;
    //     }

    //     $employees = (count($employees) == 0) ? ['_id' => ($user_id ?? '')] : $employees;
    //     // dd($employees);
    //     $result = array();
    //     $i = 0;
    //     foreach ($employees as $employee) {
    //         // dd($employee->toArray());
    //         $user_id = $employee->_id ?? '';

    //         if ($user_id == '') {
    //             return 'No User Found!';
    //         }
    //         $records = [];
    //         $records = $this->OneUserAttendanceDetailsForCSV($employee, $startDate, $endDate, $grace_period, $holiday_date_arr);
    //         $reporter_name = '';
    //         $joining_date = '';
    //         $designation_name = '';
    //         $EMPID = '';

    //         $applied_leave_count = 0;
    //         $approved_leave_count = 0;
    //         $taken_leave_count = 0;



    //         if (isset($records['user']->profile)) {

    //             if (isset($records['user']->profile->reporterDetails)) {
    //                 $reporter_name = $records['user']->profile->reporterDetails->first_name ?? '' . ' ' . $records['user']->profile->reporterDetails->last_name ?? '';
    //             }

    //             if (isset($records['user']->profile->joining_date) && $records['user']->profile->joining_date != 'null' && $records['user']->profile->joining_date != 'undefined' && $records['user']->profile->joining_date != null) {
    //                 $joining_date = $records['user']->profile->joining_date ?? '';

    //                 $joining_date = \Carbon\Carbon::parse($joining_date)->format('d/m/Y');
    //             }

    //             if (isset($records['user']->profile->getDesignation)) {
    //                 $designation_name = $records['user']->profile->getDesignation->name ?? '';
    //             }

    //             if (isset($records['user']->profile->emp_id)) {
    //                 $EMPID = $records['user']->profile->emp_id ?? '';
    //             }

    //             // fetch the default timeslot and check for late
    //             $shift_start_time = '';
    //             $shift_end_time = '';
    //             if (isset($records['user']->profile->custom_start_time)) {
    //                 $shift_start_time = $records['user']->profile->custom_start_time ?? '';
    //             }
    //             if (isset($records['user']->profile->custom_end_time)) {
    //                 $shift_end_time = $records['user']->profile->custom_end_time ?? '';
    //             }
    //             $shiftTime = '';
    //             if ($shift_start_time != '' &&  $shift_end_time != '') {

    //                 $shiftTime = $shift_start_time . '-' . $shift_end_time;
    //             }
    //             $shiftType = '';
    //             if (isset($records['user']->profile->getShift)) {
    //                 $shiftType = $records['user']->profile->getShift->name ?? '';
    //             }
    //         }


    //         $user_phone_no = '';

    //         if (isset($records['user']->address)) {

    //             if (isset($records['user']->address->phone)) {
    //                 $user_phone_no = str_replace(".", "-", $records['user']->address->phone ?? '') ?? '';
    //             }
    //         }



    //         if (isset($records['leave_details'])) {

    //             if (isset($records['leave_details']['applied_leave_count'])) {
    //                 $applied_leave_count = $records['leave_details']['applied_leave_count'] ?? 0;
    //             }

    //             if (isset($records['leave_details']['approved_leave_count'])) {
    //                 $approved_leave_count = $records['leave_details']['approved_leave_count'] ?? 0;
    //             }

    //             if (isset($records['leave_details']['taken_leave_count'])) {
    //                 $taken_leave_count = $records['leave_details']['taken_leave_count'] ?? 0;
    //             }
    //         }

    //         $result[$i] = array(

    //             $EMPID,
    //             $records['user']->first_name ?? '',
    //             $records['user']->last_name ?? '',
    //             $designation_name,
    //             $shiftType,
    //             $shiftTime,
    //             $reporter_name,

    //             $applied_leave_count . '',
    //             $approved_leave_count . '',
    //             $taken_leave_count . '',

    //             $records['DateRangewiseAllsessionHours'] ?? '',
    //             $records['DateRangewiseAllTotalHours'] ?? '',
    //             $records['DateRangewiseAllBreakHours'] ?? '',


    //         );


    //         $col = 0;
    //         foreach ($records['attendance'] as $dateWiseItem) {


    //             // check for holiday and weekends
    //             $isHoliday     = $dateWiseItem['IsHoliday'] ?? '';
    //             $isWeekends    = $dateWiseItem['IsWeekEnd'] ?? '';
    //             $loginTime     = $dateWiseItem['login'] ?? '';
    //             $session_type  = $dateWiseItem['session_type'] ?? '';

    //             if ($isHoliday == 'Yes' || $isWeekends == 'Yes') {
    //                 if ($loginTime != null &&  $loginTime != '') {
    //                     array_push($result[$i], 'Present');  //.'['.$session_type .']'
    //                 } elseif ($isHoliday == 'Yes') {
    //                     array_push($result[$i], 'CO. OFF');
    //                 } elseif ($isWeekends == 'Yes') {
    //                     array_push($result[$i], 'W.O');
    //                 } else {
    //                     array_push($result[$i], 'N/A');
    //                 }

    //                 array_push($mark_weekoff_holiday_row_array, $i + 2);
    //                 array_push($mark_weekoff_holiday_col_array, $col);
    //             } else {
    //                 // check col exist 

    //                 if (count($variable_col_name_arr) > 0) {
    //                     if (in_array("Login Time", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['login'] ?? '');
    //                     }
    //                     if (in_array("Logout Time", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['logout'] ?? '');
    //                     }
    //                     if (in_array("Session Time", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['session_time'] ?? '');
    //                     }
    //                     if (in_array("Work Time", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['work_time'] ?? '');
    //                     }
    //                     if (in_array("Break Time", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['break_time'] ?? '');
    //                     }
    //                     if (in_array("IsOnLeave", $variable_col_name_arr)) {
    //                         array_push($result[$i], $dateWiseItem['IsOnLeave'] ?? '');
    //                     }
    //                 } else {
    //                     array_push(
    //                         $result[$i],
    //                         // $dateWiseItem['date']??'',
    //                         // $dateWiseItem['day']??'',
    //                         $dateWiseItem['login'] ?? '',
    //                         $dateWiseItem['logout'] ?? '',
    //                         //$dateWiseItem['shiftType']??'',
    //                         // $dateWiseItem['shiftTime']??'',
    //                         // $dateWiseItem['IsPresent']??'',
    //                         //$dateWiseItem['isLate']??'',
    //                         // $dateWiseItem['session_type']??'',

    //                         $dateWiseItem['session_time'] ?? '',
    //                         $dateWiseItem['work_time'] ?? '',
    //                         $dateWiseItem['break_time'] ?? '',

    //                         //$dateWiseItem['IsHoliday']??'',
    //                         //$dateWiseItem['IsWeekEnd']??'',
    //                         $dateWiseItem['IsOnLeave'] ?? ''
    //                     );
    //                 }

    //                 // mark color logic for late and work time ccomented
    //                 // if (in_array("Login Time", $variable_col_name_arr)) {
    //                 //     if($dateWiseItem['isLate']=='Yes'){
    //                 //         array_push($mark_late_row_array, $i+2);
    //                 //         array_push($mark_late_col_array, $col);
    //                 //     }       

    //                 //     // array_push($mark_late_row_array, $i+2);
    //                 //     // array_push($mark_late_col_array, $col);
    //                 // }

    //                 // if (in_array("Work Time", $variable_col_name_arr)) {
    //                 //     if($dateWiseItem['session_type']=='Half Day' || $dateWiseItem['session_type'] == 'Less Than Half Day'){
    //                 //         array_push($mark_work_time_row_array, $i+2);
    //                 //         array_push($mark_work_time_col_array, $col);
    //                 //     }     

    //                 //     // array_push($mark_work_time_row_array, $i+2);
    //                 //     // array_push($mark_work_time_col_array, $col);
    //                 // }
    //             }

    //             $col++;
    //         }

    //         $i++;
    //     }

    //     return [
    //         'result' => $result,
    //         'mark_work_time_row_array' => $mark_work_time_row_array,
    //         'mark_work_time_col_array' => $mark_work_time_col_array,
    //         'mark_late_row_array' => $mark_late_row_array,
    //         'mark_late_col_array' => $mark_late_col_array,
    //         'mark_weekoff_holiday_row_array' => $mark_weekoff_holiday_row_array,
    //         'mark_weekoff_holiday_col_array' => $mark_weekoff_holiday_col_array

    //     ];
    // }
    public function resultDataWithColorMarkedForCSV_XLS_export($startDate, $endDate, $user_id, $col_array, $fixed_col_length, $variable_col_length, $variable_col_name_arr, $arr_pos_weekend_holiday, $searchData, $filterShiftType, $tenantid)
    {
        $tenant_id = Auth::user()->tenant_id;
        // $user= Auth::user();
        set_time_limit(180);
        $mark_work_time_row_array = [];
        $mark_work_time_col_array = [];
        $mark_late_row_array = [];
        $mark_late_col_array = [];
        $mark_weekoff_holiday_row_array = [];
        $mark_weekoff_holiday_col_array = [];
        $carbon_start_date = Carbon::parse($startDate)->format("Y-m-d");
        $carbon_end_date = Carbon::parse($endDate)->format("Y-m-d");

        $tenantConfig = \App\Models\TenantConfig::where('tenant_id', $tenant_id)->first();
        $shiftTypeStatus = [1, 2];
        $ShiftTypeCount = 0;
        // Pull shift types from tenant config
        if ($tenantConfig && isset($tenantConfig->config['shift_type'])) {
            $shiftTypeConfig = $tenantConfig->config['shift_type'];
            $ShiftTypeCount = count($shiftTypeConfig);
        }

        // Get grace period and unit from tenant config if available
        $grace_period = null;
        $grace_unit = null;
        if ($tenantConfig && isset($tenantConfig->config['thresholds']['details']['grace_period'])) {
            $grace_period = $tenantConfig->config['thresholds']['details']['grace_period'];
            $grace_unit = isset($tenantConfig->config['thresholds']['details']['grace_unit'])
                ? $tenantConfig->config['thresholds']['details']['grace_unit'] : 'm';
        }

        if ($grace_unit == 'm') {
            $grace_period = $grace_period * 60;
        } else if ($grace_unit == 'h') {
            $grace_period = $grace_period * 60 * 60;
        } else {
            $grace_period = $grace_period;
        }

        $holidays = Holiday::where('status', true)->where('tenant_id', $tenantid)->get();
        $holidaysCount = 0;
        $holiday_arr = [];
        $holiday_date_arr = [];
        foreach ($holidays as $holiday) {
            if (Carbon::parse($holiday->start_date)->lessThanOrEqualTo(Carbon::parse($carbon_end_date)->addHours(23)->addMinutes(59)) && Carbon::parse($holiday->end_date)->greaterThanOrEqualTo(Carbon::parse($carbon_start_date))) {
                $period = CarbonPeriod::create($holiday->start_date, $holiday->end_date);
                foreach ($period as $dateItem) {
                    array_push($holiday_arr, new DateTime($dateItem->format('Y-m-d')));
                    array_push($holiday_date_arr, $dateItem->format('Y-m-d'));
                    $holidaysCount++;
                }
            }
        }
        //search data
        if ($searchData != null) {
            $search = preg_replace('/\s\s+/', ' ', $searchData);
            $search = trim($search);
            $search_arr = [];
            if ($search != '') {
                $search_arr = explode(" ", $search);
            }
            $first_name = '';
            $last_name = '';
            if (count($search_arr) > 2) {
                $first_name = $search_arr[0] . ' ' . $search_arr[1];
                for ($i = 2; $i < count($search_arr); $i++) {
                    $last_name = $search_arr[$i] . ' ';
                }
            } else if (count($search_arr) == 2) {
                $first_name = $search_arr[0];
                $last_name = $search_arr[1];
            } else if (count($search_arr) == 1) {
                $first_name =  $last_name = $search_arr[0];
            }
            $first_name = trim($first_name);
            $last_name = trim($last_name);
        } else {
            $first_name = $last_name = null;
            $search_arr = [];
        }

        if ($filterShiftType != '') {
            $shiftTypeStatus = array_map('intval', json_decode($filterShiftType));
        }

        $user = Auth::user();
        $employees = [];

        $employees =  User::with(
            [
                'profile',
                'address:user_id,phone',
                'leaveBalance',
                'approvedLeaves' =>
                function ($query) use ($carbon_start_date, $carbon_end_date) {
                    $query->where('details.date', '>=', $carbon_start_date)
                        ->where('details.date', '<=', $carbon_end_date)
                        ->where('leave_status', 2);
                },
                'appliedLeaves' =>
                function ($query) use ($carbon_start_date, $carbon_end_date) {
                    $query->where('details.date', '>=', $carbon_start_date)
                        ->where('details.date', '<=', $carbon_end_date);
                },
                'attendances' =>
                function ($query) use ($carbon_start_date, $carbon_end_date) {
                    $query->whereBetween('date', [new DateTime($carbon_start_date), new DateTime($carbon_end_date . "08:00:00")])
                        ->where(function ($query) {
                            $query->where(function ($q) {
                                $q->where('type', 'in')
                                    ->where('shift', 'start');
                            })
                                ->orWhere(function ($q) {
                                    $q->where('type', 'out')
                                        ->where('shift', 'over');
                                });
                        });
                },
                'shiftTimes' =>
                function ($query) use ($carbon_start_date, $carbon_end_date) {
                    $query->where('shift_date', '>=', Carbon::parse($carbon_start_date)->format("d-m-Y"))
                        ->where('shift_date', '<=', Carbon::parse($carbon_end_date)->format("d-m-Y"));
                },
                'workSummary' =>
                function ($query) use ($carbon_start_date, $carbon_end_date) {
                    $query->whereBetween('date', [new DateTime($carbon_start_date), new DateTime($carbon_end_date . "08:00:00")]);
                }
            ]
        )
            ->where("role_id", '!=', 1)
            ->where(function ($query) use ($user, $user_id, $first_name, $last_name, $searchData, $search_arr, $shiftTypeStatus, $ShiftTypeCount) {
                if ($user_id != null && $user_id != '') {
                    $query->where("_id", $user_id);
                } else {
                    if ($user->hasPermission('is_reporter')) {
                        $userIds = Employee::where("reporter", $user->id)->pluck('user_id')->toArray();
                        $query->whereHas('profile', function ($query) use ($user) {
                            $query->where("reporter", $user->id)->orWhere("user_id", $user->id);
                        });
                    }
                    // Check: if user is not 'is_reporter'
                    if (!$user->hasPermission('is_reporter')) {
                        $query->whereHas('profile', function ($query) use ($user) {
                            $query->where("user_id", $user->id);
                        });
                    }
                }
                if (count($shiftTypeStatus) < $ShiftTypeCount && count($shiftTypeStatus) > 0) {
                    $query->whereHas('profile', function ($query1) use ($shiftTypeStatus) {
                        $query1->whereIn("shift", $shiftTypeStatus);
                    });
                }
                if ($searchData != "" && $searchData != null && $searchData != 'null') {
                    if (count($search_arr) >= 2) {
                        $query->where("first_name", "like", "{$first_name}%")
                            ->where("last_name", "like", "{$last_name}%");
                    } else if ($first_name != '' && $last_name != '' &&  $first_name != null && $last_name != null) {
                        $query->where(function ($query) use ($first_name, $last_name) {
                            $query->where("first_name", "like", "{$first_name}%")
                                ->orWhere("last_name", "like", "{$last_name}%");
                        });
                    } else {
                    }
                }
            })
            ->where("is_active", true)->orderBy("first_name")->get();

        $employees = (count($employees) == 0) ? ['_id' => ($user_id ?? '')] : $employees;
        $result = array();
        $i = 0;
        foreach ($employees as $employee) {
            $user_id = $employee->_id ?? '';
            if ($user_id == '') {
                return 'No User Found!';
            }
            $records = [];
            $records = $this->OneUserAttendanceDetailsForCSV($employee, $startDate, $endDate, $grace_period, $holiday_date_arr, $tenant_id);
            $reporter_name = '';
            $joining_date = '';
            $designation_name = '';
            $EMPID = '';
            $applied_leave_count = 0;
            $approved_leave_count = 0;
            $taken_leave_count = 0;
            if (isset($records['user']->profile)) {
                if (isset($records['user']->profile->reporterDetails)) {
                    $reporter_name = ($records['user']->profile->reporterDetails->first_name ?? '') . ' ' . ($records['user']->profile->reporterDetails->last_name ?? '');
                }
                if (isset($records['user']->profile->joining_date) && $records['user']->profile->joining_date != 'null' && $records['user']->profile->joining_date != 'undefined' && $records['user']->profile->joining_date != null) {
                    $joining_date = $records['user']->profile->joining_date ?? '';
                    $joining_date = \Carbon\Carbon::parse($joining_date)->format('d/m/Y');
                }
                if (isset($records['user']->profile->getDesignation)) {
                    $designation_name = $records['user']->profile->getDesignation->name ?? '';
                }
                if (isset($records['user']->profile->emp_id)) {
                    $EMPID = $records['user']->profile->emp_id ?? '';
                }
                $shift_start_time = '';
                $shift_end_time = '';
                if (isset($records['user']->profile->custom_start_time)) {
                    $shift_start_time = $records['user']->profile->custom_start_time ?? '';
                }
                if (isset($records['user']->profile->custom_end_time)) {
                    $shift_end_time = $records['user']->profile->custom_end_time ?? '';
                }
                $shiftTime = '';
                if ($shift_start_time != '' &&  $shift_end_time != '') {
                    $shiftTime = $shift_start_time . '-' . $shift_end_time;
                }
                $shiftType = '';
                if (isset($records['user']->profile->getShift)) {
                    $shiftType = $records['user']->profile->getShift->name ?? '';
                }
            }
            $user_phone_no = '';
            if (isset($records['user']->address)) {
                if (isset($records['user']->address->phone)) {
                    $user_phone_no = str_replace(".", "-", $records['user']->address->phone ?? '') ?? '';
                }
            }
            if (isset($records['leave_details'])) {
                if (isset($records['leave_details']['applied_leave_count'])) {
                    $applied_leave_count = $records['leave_details']['applied_leave_count'] ?? 0;
                }
                if (isset($records['leave_details']['approved_leave_count'])) {
                    $approved_leave_count = $records['leave_details']['approved_leave_count'] ?? 0;
                }
                if (isset($records['leave_details']['taken_leave_count'])) {
                    $taken_leave_count = $records['leave_details']['taken_leave_count'] ?? 0;
                }
            }
            $result[$i] = array(
                $EMPID,
                $records['user']->first_name ?? '',
                $records['user']->last_name ?? '',
                $designation_name,
                $shiftType,
                $shiftTime,
                $reporter_name,
                $applied_leave_count . '',
                $approved_leave_count . '',
                $taken_leave_count . '',
                $records['DateRangewiseAllsessionHours'] ?? '',
                $records['DateRangewiseAllTotalHours'] ?? '',
                $records['DateRangewiseAllBreakHours'] ?? '',
            );
            $col = 0;
            foreach ($records['attendance'] as $dateWiseItem) {
                // check for holiday and weekends
                $isHoliday     = $dateWiseItem['IsHoliday'] ?? '';
                $isWeekends    = $dateWiseItem['IsWeekEnd'] ?? '';
                $loginTime     = $dateWiseItem['login'] ?? '';
                $session_type  = $dateWiseItem['session_type'] ?? '';
                if ($isHoliday == 'Yes' || $isWeekends == 'Yes') {
                    if ($loginTime != null &&  $loginTime != '') {
                        array_push($result[$i], 'Present');
                    } elseif ($isHoliday == 'Yes') {
                        array_push($result[$i], 'CO. OFF');
                    } elseif ($isWeekends == 'Yes') {
                        array_push($result[$i], 'W.O');
                    } else {
                        array_push($result[$i], 'N/A');
                    }
                    array_push($mark_weekoff_holiday_row_array, $i + 2);
                    array_push($mark_weekoff_holiday_col_array, $col);
                } else {
                    if (count($variable_col_name_arr) > 0) {
                        if (in_array("Login Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['login'] ?? '');
                        }
                        if (in_array("Logout Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['logout'] ?? '');
                        }
                        if (in_array("Session Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['session_time'] ?? '');
                        }
                        if (in_array("Work Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['work_time'] ?? '');
                        }
                        if (in_array("Break Time", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['break_time'] ?? '');
                        }
                        if (in_array("IsOnLeave", $variable_col_name_arr)) {
                            array_push($result[$i], $dateWiseItem['IsOnLeave'] ?? '');
                        }
                    } else {
                        array_push(
                            $result[$i],
                            $dateWiseItem['login'] ?? '',
                            $dateWiseItem['logout'] ?? '',
                            $dateWiseItem['session_time'] ?? '',
                            $dateWiseItem['work_time'] ?? '',
                            $dateWiseItem['break_time'] ?? '',
                            $dateWiseItem['IsOnLeave'] ?? ''
                        );
                    }
                }
                $col++;
            }
            $i++;
        }
        return [
            'result' => $result,
            'mark_work_time_row_array' => $mark_work_time_row_array,
            'mark_work_time_col_array' => $mark_work_time_col_array,
            'mark_late_row_array' => $mark_late_row_array,
            'mark_late_col_array' => $mark_late_col_array,
            'mark_weekoff_holiday_row_array' => $mark_weekoff_holiday_row_array,
            'mark_weekoff_holiday_col_array' => $mark_weekoff_holiday_col_array
        ];
    }

    public function resultDataWithColorMarkedForFlagCSV_XLS_export($startDate, $endDate, $user_id, $col_array, $fixed_col_length, $variable_col_length, $variable_col_name_arr, $searchData)
    {

        set_time_limit(180);


        $carbon_start_date = Carbon::parse($startDate)->format("Y-m-d");
        $carbon_end_date = Carbon::parse($endDate)->format("Y-m-d");




        //search data

        if ($searchData != null) {
            $search = preg_replace('/\s\s+/', ' ', $searchData);
            $search = trim($search);
            $search_arr = [];
            if ($search != '') {
                $search_arr = explode(" ", $search);
            }

            $first_name = '';
            $last_name = '';

            if (count($search_arr) > 2) {

                $first_name = $search_arr[0] . ' ' . $search_arr[1];
                for ($i = 2; $i < count($search_arr); $i++) {
                    $last_name = $search_arr[$i] . ' ';
                }
            } else if (count($search_arr) == 2) {
                $first_name = $search_arr[0];
                $last_name = $search_arr[1];
            } else if (count($search_arr) == 1) {
                $first_name =  $last_name = $search_arr[0];
            }

            $first_name = trim($first_name);
            $last_name = trim($last_name);
        } else {
            $first_name = $last_name = null;
            $search_arr = [];
        }


        // result data

        $flags = Flag::with('user')->get();
        $result = array();
        $i = 0;
        foreach ($flags as $flag) {
            // Push an array of values into $result
            $result[$i] = array(
                'created_at' => $flag['created_at'],
                'created_at' => $flag['created_at'],
                'user_first_name' => $flag['user']['first_name'],
                'flag_topic' => $flag['flag_topic'],
                'flag_details' => $flag['flag_details']
            );
            $i++;
        }
        return [
            'result' => $result,


        ];
    }

    public function getCellRangeAndMarkedColor($col_array, $variable_col_name_arr, $fixed_col_length, $arr_pos_weekend_holiday, $mark_work_time_row_array, $mark_late_row_array, $mark_late_col_array, $mark_work_time_col_array, $variable_col_length, $mark_weekoff_holiday_row_array, $mark_weekoff_holiday_col_array)
    {


        $alphabetRange  = range('A', 'Z');

        // $alphabet       = $alphabetRange[$this->totalValue+6]; // returns Alphabet

        //  dd($alphabetRange[100]);

        // $alphabet       = $alphabetRange[count($this->col_array)-1];

        //$totalRow       = (count($this->attributeSets) * 3) + count($this->allItems)+1;
        //$totalRow       = (10 * 3) +10+1;
        // $totalRow       = 1;
        // $cellRange      = 'A1:'.$alphabet.$totalRow;
        // $cellRange      = 'A2:B3';
        // $cellRange = 'A1:C1';


        $cellRange = [];

        $k = 0;
        for ($i = 0; $i < count($col_array); $i++) {

            if ($i < 26) {
                $cellRange[$k++] = $alphabetRange[$i];
            } else {

                $s = $i / 26;
                $m = $i % 26;
                $cellRange[$k++] = $alphabetRange[$s - 1] . $alphabetRange[$m];
            }
        }

        // dd(count($cellRange));
        $cellRangeArr = [];
        $markRedCellRangeArr = [];
        $k = 0;
        $j = 0;
        $start_index = 0;
        $size = count($cellRange);
        $flag = 0;

        $index_mark_color = 0;
        $index_mark_late_color = 0;

        if (in_array("Work Time", $variable_col_name_arr)) {
            $work_time_pos_in_variable_col = array_search('Work Time', $variable_col_name_arr);
        } else {
            $work_time_pos_in_variable_col = 3;
        }

        if (in_array("Login Time", $variable_col_name_arr)) {
            $login_pos_in_variable_col = array_search('Login Time', $variable_col_name_arr);
        } else {
            $login_pos_in_variable_col = 0;
        }

        for ($index = 0; $index < $size; $index++) {

            // $cellRange = 'A1:C1';
            if ($flag == 0) {
                if ($index == $fixed_col_length - 1) {

                    $cellRangeArr[$j++] = $cellRange[$start_index] . '1:' . $cellRange[$index] . '1';
                    $start_index = $index + 1;
                    $flag = 1;
                    //dd($fixed_col_length,$cellRangeArr);
                }
            }
            if ($flag == 1) {
                if (!in_array($index, $arr_pos_weekend_holiday)) {
                    if (in_array("Login Time", $variable_col_name_arr)) {
                        if (($start_index + $login_pos_in_variable_col) == $index) {

                            foreach ($mark_late_col_array as $key => $value) {
                                if ($index_mark_late_color == $value) {
                                    $markRedCellRangeArr[$k++] = $cellRange[$index] . $mark_late_row_array[$key] . ':' . $cellRange[$index] . $mark_late_row_array[$key];
                                }
                            }
                            $index_mark_late_color++;
                        }
                    }

                    if (in_array("Work Time", $variable_col_name_arr)) {
                        if (($start_index + $work_time_pos_in_variable_col) == $index) {

                            foreach ($mark_work_time_col_array as $key => $value) {
                                if ($index_mark_color == $value) {
                                    $markRedCellRangeArr[$k++] = $cellRange[$index] . $mark_work_time_row_array[$key] . ':' . $cellRange[$index] . $mark_work_time_row_array[$key];
                                }
                            }
                            $index_mark_color++;
                        }
                    }
                    if (($start_index + $variable_col_length - 1) == $index) {
                        $cellRangeArr[$j++] = $cellRange[$start_index] . '1:' . $cellRange[$index] . '1';
                        $start_index = $index + 1;
                    }
                } else {
                    $cellRangeArr[$j++] = $cellRange[$start_index] . '1:' . $cellRange[$index] . '1';
                    $start_index = $index + 1;
                }
            }
        }

        return ['cellRangeArr' => $cellRangeArr, 'markRedCellRangeArr' => $markRedCellRangeArr];
    }

    public function workSummaryByAttendanceIdFullDayOrNot($attendance_id, $maxSessionHours)
    {
        $work_summary = AttendanceHoursSummary::find($attendance_id);

        if ($work_summary != null) {
            if ($work_summary->working_hours >= $maxSessionHours) {
                return true;
            }
        }

        return false;
    }

    public function sumOfsubstractedResultsOfTwoArrays($arr1, $arr2, $adjusted_value)
    {

        // dd($arr1, $arr2 , $adjusted_value);
        if (count($arr1) > count($arr2)) {
            if ($adjusted_value > 0) {
                $arr1_max = end($arr1);

                if ($arr1_max < $adjusted_value) {
                    array_push($arr2, $adjusted_value);
                } else {
                    array_push($arr2, $arr1_max);
                }
            } else {
                array_pop($arr1);
            }
        }

        if (count($arr1) == 0 &&  count($arr2) == 0) {
            return 0;
        } else {

            $subtracted = array_map(function ($x, $y) {
                return $y - $x;
            }, $arr1, $arr2);
            $result     = array_combine(array_keys($arr1), $subtracted);
            return  array_sum($result);
        }
    }

    public function convertRoundNextTimestamp($timestamp)
    {

        if ($timestamp > 60) {
            $rem = $timestamp % 60;
            $ext = 60 - $rem;
            $timestamp = $timestamp + $ext;
        }
        return $timestamp;
    }

    public function convertRoundPreviousTimestamp($timestamp)
    {

        if ($timestamp > 60) {
            $rem = $timestamp % 60;
            $timestamp = $timestamp - $rem;
        }
        return $timestamp;
    }

    private function checkExceedBreakTimeByAttendanceId($attendance_id, $maxDailyBreakMinutes)
    {
        if (!$attendance_id) {
            return false;
        }

        $work_summary = AttendanceHoursSummary::where('attendance_id', $attendance_id)->first();
        if ($work_summary && isset($work_summary->break_hours)) {
            $maxBreakSeconds = $maxDailyBreakMinutes * 60;
            return $work_summary->break_hours >= $maxBreakSeconds;
        }

        return false;
    }
    public function isDuplicateClockEventCall($last_clock_type, $requsted_clock_msg)
    {

        $requested_clock_type = '';
        if ($requsted_clock_msg == 'Clocking in') {
            $requested_clock_type = 'in';
        } else {
            $breakTypeCount = BreakType::where('name', $requsted_clock_msg)->count();
            if ($breakTypeCount > 0) {
                $requested_clock_type = 'out';
            }
        }

        if ($requested_clock_type  == '') {
            return true;
        }

        return ($last_clock_type == $requested_clock_type) ? true : false;
    }
}
