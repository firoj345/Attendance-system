<?php

namespace App\Traits;

use Carbon\Carbon;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\TenantConfig;
use MongoDB\BSON\Decimal128;
use App\Models\ShiftChangeRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

trait LeaveHelper
{

    public function is_decimal($val)
    {
        return is_numeric($val) && floor($val) != $val;
    }

    public function calculateLeaveAccrual($months, $flag, $empType, $multiplier, $maxDays,$probationDays,$noticeDays) {
    $accrued = $flag ? $months * $multiplier : 0;
    if (in_array($empType, ['Probation period', 'Notice period'])) {
        $maxMonths = $accrualRules[$empType]['max_months'] ?? 
            ($empType === 'Probation period' ? ceil($probationDays / 30) : ceil($noticeDays / 30));
        $months = min($months, $maxMonths);
        $accrued = $months * $multiplier;
    }
    $accrued = min($accrued, $maxDays); 
    return $this->is_decimal($accrued) ? $accrued : intval($accrued);
}

public function calculateRemainingLeavesByEmpStatus($user, $tenantConfig) {
    $allocatedLeavesArr = [];
    $balancedLeavesArr = [];

    $config = $tenantConfig->config;
    $renewalMonth = $tenantConfig->fiscal_year_start_month ?? 4;
    $probationDays = $config['employee_type_rules']['probation_period_days'] ?? 180;
    $noticeDays = $config['employee_type_rules']['notice_period_days'] ?? 90;
    $accrualRules = $config['leave_accrual_rules'] ?? [];
    $currentDate = Carbon::now();
    $currentMonth = $currentDate->month;
    $currentYear = $currentDate->year;
    $currentSessionRenewalDateStr = ($currentMonth < $renewalMonth) 
        ? $currentYear . '-' . ($renewalMonth - 1) . '-31' 
        : ($currentYear + 1) . '-' . ($renewalMonth - 1) . '-31';
    $currentSessionRenewalDate = Carbon::parse($currentSessionRenewalDateStr);

    $joiningDate = $this->parseDate($user->profile->joining_date);
    $confirmationDate = $this->parseDate($user->profile->confirmation_date) ?? 
        ($joiningDate ? $joiningDate->copy()->addDays($probationDays) : null);
    $noticePeriodDate = $this->parseDate($user->profile->notice_period_start_date);

    $empStatus = $user->profile->emp_status ?? 'Probation period';
    $flagType = $empStatus;
    $commonFlag = false;

    if ($empStatus === 'Confirm') {
        $flagType = 'Confirm';
        $startDate = ($confirmationDate && $confirmationDate > $currentDate) ? $joiningDate : $confirmationDate;
        $commonFlag = !($confirmationDate && $confirmationDate > $currentDate);
    } elseif ($empStatus === 'Notice period') {
        $flagType = $noticePeriodDate && $noticePeriodDate > $currentDate ? 'Confirm' : 'Notice period';
        $startDate = $noticePeriodDate && $noticePeriodDate <= $currentDate ? $noticePeriodDate : 
            ($confirmationDate && $confirmationDate > $currentDate ? $joiningDate : $confirmationDate);
        $commonFlag = $flagType === 'Confirm' || ($noticePeriodDate && $noticePeriodDate <= $currentDate);
    } else {
        $flagType = 'Probation period';
        $startDate = $joiningDate;
        $commonFlag = $joiningDate && $joiningDate <= $currentDate;
    }

    $diffInMonthsCommon = $startDate ? $this->diff_in_month_btwn_two_dates($currentSessionRenewalDate, $startDate) + 1 : 12;

    $leaveTypes = collect($config['leave_types'] ?? []);
    if (!$leaveTypes->firstWhere('name', 'LWP')) {
        $leaveTypes->push(['name' => 'LWP', 'max_days' => $config['lwp_max'] ?? 30]);
    }

    foreach ($leaveTypes as $leave) {
        $leaveName = $leave['name'];
        $rules = $accrualRules[$flagType] ?? ['max_months' => 12, 'multipliers' => []];
        $multiplier = $rules['multipliers'][$leaveName] ?? 
            ($flagType === 'Confirm' ? ($leave['max_days'] ?? 0) / 12 : 0);
        $accrued = $this->calculateLeaveAccrual(
            $diffInMonthsCommon,
            $commonFlag,
            $flagType,
            $multiplier,
            $leave['max_days'] ?? 0,
            $probationDays,
            $noticeDays
        );
    
        $allocatedLeavesArr[$leaveName] = $accrued;
        $balancedLeavesArr[$leaveName] = $accrued; 
    }

    return ['allocated_leaves_arr' => $allocatedLeavesArr, 'balanced_leaves_arr' => $balancedLeavesArr];
}
   public function parseDate($date) {
        return ($date && $date !== 'null' && $date !== 'undefined') ? Carbon::parse($date) : null;
    }



    public function checkingLeaveStartAndEndBetweenYearEnding($user)
    {

        $year = date("Y");

        $renewal_start_date = $year . '-04-01';


        $leaves = Leave::where(["leave_status" => 2, "user_id" => $user->id])
            ->where('details.date', '>=', $renewal_start_date)
            ->get();


        $deducted_balance_leave_arr = ["1" => 0, "2" => 0, "3" => 0];  // cl,sl,lwp

        foreach ($leaves as $leave) {

            $leave_details = $leave->details;
            foreach ($leave_details as $each_day_leave) {


                $each_session_value = $each_day_leave['session'] == 'FULL DAY' ? 1 : .5;
                if ($each_day_leave['type'] == 'CL') {
                    $deducted_balance_leave_arr['1'] +=  $each_session_value;
                } else if ($each_day_leave['type'] == 'SL') {
                    $deducted_balance_leave_arr['2'] +=  $each_session_value;
                } else if ($each_day_leave['type'] == 'LWP') {
                    $deducted_balance_leave_arr['3'] +=  $each_session_value;
                } else {
                }
            }
        }

        if ($deducted_balance_leave_arr['1'] > 0 || $deducted_balance_leave_arr['2'] > 0 || $deducted_balance_leave_arr['3'] > 0) {
            return ['status' => 1, 'deducted_leaves' => $deducted_balance_leave_arr];
        } else {
            return ['status' => 0, 'deducted_leaves' => []];
        }
    }

    public function checkLeaveDateAcceptanceStatus($user_id, $appiled_dates_arr, $appliedLeaveID)
    {

        if (count($appiled_dates_arr) == 0) {
            return [];
        }

        $alreadyApprovedLeaves   = Leave::select('_id', 'details')
            ->where("user_id", $user_id)
            ->where('leave_status', 2)
            ->whereIn('details.date', $appiled_dates_arr)
            ->where(function ($query) use ($appliedLeaveID) {
                if ($appliedLeaveID != '' && $appliedLeaveID != null) {
                    $query->whereNotIn("_id", [$appliedLeaveID]);
                }
            })
            ->get();

        $approvedDatesList = [];
        if (isset($alreadyApprovedLeaves)) {
            foreach ($alreadyApprovedLeaves as $alreadyApprovedDates) {
                foreach ($alreadyApprovedDates->details as $approvedleave) {

                    if (in_array($approvedleave['date'], $appiled_dates_arr)) {
                        array_push($approvedDatesList, $approvedleave['date']);
                    }
                }
            }
        }

        return  array_unique($approvedDatesList);
    }
    public function checkPendingOrApprovedLeaves($user_id, $applied_dates_arr,$tenant_id, $currentLeaveID = null)
    {
        if (count($applied_dates_arr) === 0) {
            return [];
        }

        // Check leaves with status pending (1) or approved (2)
        $existingLeaves = Leave::select('_id', 'details')
            ->where("user_id", $user_id)
            ->where('tenant_id',$tenant_id)
            ->whereIn('leave_status', [1, 2])
            ->where(function ($query) use ($currentLeaveID) {
                if (!empty($currentLeaveID)) {
                    $query->whereNotIn("_id", [$currentLeaveID]);
                }
            })
            ->get();

        $clashingDates = [];

        foreach ($existingLeaves as $leave) {
            foreach ($leave->details as $detail) {
                $leaveDate = Carbon::parse($detail['date'])->format('Y-m-d');
                if (in_array($leaveDate, $applied_dates_arr)) {
                    $clashingDates[] = $leaveDate;
                }
            }
        }

        return array_unique($clashingDates);
    }

    public function checkPendingOrApprovedShiftChanges($user_id, $applied_dates_arr, $tenant_id, $currentShiftChangeID = null)
    {
        if (count($applied_dates_arr) === 0) {
            return [];
        }

        $existingShiftChanges = ShiftChangeRequest::select('_id', 'details')
            ->where('user_id', $user_id)
            ->where('tenant_id', $tenant_id)
            ->whereIn('leave_status', [1, 2])
            ->when(!empty($currentShiftChangeID), function ($query) use ($currentShiftChangeID) {
                $query->whereNotIn('_id', [$currentShiftChangeID]);
            })
            ->get();
        $clashingDates = [];
        foreach ($existingShiftChanges as $shiftChange) {
            foreach ($shiftChange->details as $detail) {
                $shiftDate = Carbon::parse($detail['date'])->format('Y-m-d');
                if (in_array($shiftDate, $applied_dates_arr)) {
                    $clashingDates[] = $shiftDate;
                }
            }
        }

        return array_unique($clashingDates);
    }



    public function sendLeaveNotificationMail(
        $notify_type,
        $info,
        $sender_email,
        $receiver_email,
        $leave_data,
        $monthlyAppliedLeaveArr,
        $leaveBalanceArr,
        $management_user,
        $reply_data,
        $timeoff_mail,
        $members_email,
        $self_reply,
        $leave_days
    ) {

        // Log::info(' $leave_days : ' .  $leave_days);

        $email_template = $notify_type == 'Leave' ? 'emails.apply-leave' : 'emails.reply-leave';
        $company_logo = HOST_URL . '/images/logo.png';

        $leave_type_data = LeaveType::all();

        if ($management_user != null) {
            $management_user_designation = $management_user->profile->getDesignation->name ?? '';
            $management_user_emp_id = $management_user->profile->emp_id ?? '';
        }

        if ($reply_data != null) {
            $reply_msg = $reply_data['leave_reply'] ?? null;
            $reply_file = $reply_data['file'] ?? null;

            if ($reply_file != null && $reply_file != 'null') {
                $reply_file = HOST_URL . $reply_file;
            }
        }

        $applied_leave_user_attached_file = null;

        if ($leave_data->files != null && $leave_data->files != 'null' && $leave_data->files != '') {
            $applied_leave_user_attached_file = $leave_data->files;
        }

        $modified_status = $leave_data->modified_status ?? 0;

        $applied_details =  $modified_status == 1 ? ($leave_data->applied_details ?? []) : [];

        $leave_applicant_name = ($leave_data->user->first_name ?? '') . ' ' . ($leave_data->user->last_name ?? '');


        if ($notify_type == 'Leave') {
            $data_arr = array(
                'name' => $info['first_name'] . " " . $info['last_name'],
                'leave_link' => HOST_URL . '/leave-requests/' . $info['notify_type_details_id'],
                'company_logo' =>   $company_logo,
                'leave_reason' => $leave_data->reason ?? '',
                'is_emergency' => $leave_data->emergency ?? false,
                'total_days_descriptions' => $leave_data->total_days_descriptions ?? '',
                'leave_type_one_more' => $leave_data->leave_type ?? '',
                'title' =>  $leave_data->title ?? '',
                'start_date' => Carbon::parse($leave_data->start_date)->format('F jS, Y'),
                'end_date' => Carbon::parse($leave_data->end_date)->format('F jS, Y'),
                'details' => $leave_data->details ?? [],
                'designation' => $leave_data->user->profile->getDesignation->name ?? '',
                'emp_id' => $leave_data->user->profile->emp_id ?? '',
                'monthlyAppliedLeaveArr' => $monthlyAppliedLeaveArr,
                'leaveBalanceArr' => $leaveBalanceArr,
                'leave_type_data' => $leave_type_data,
                'leave_status' => $leave_data->status->name ?? '',
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'modified_status' =>  $modified_status ?? 0,
                'applied_details' =>  $applied_details ?? 0,

            );
        } else {
            $data_arr = array(
                'management_user_name' => $info['first_name'] . " " . $info['last_name'],
                'management_user_designation' => $management_user_designation,
                'management_user_emp_id' => $management_user_emp_id,
                'name' => $leave_applicant_name,
                'leave_link' => HOST_URL . '/leave-requests/' . $info['notify_type_details_id'],
                'message' => ($info['message'] != 'null' && $info['message'] != null) ? $info['message'] : '',
                'leave_status' => $leave_data->status->name ?? '',
                'company_logo' =>   $company_logo,

                'leave_reason' => $leave_data->reason ?? '',
                'is_emergency' => $leave_data->emergency ?? false,
                'total_days_descriptions' => $leave_data->total_days_descriptions ?? '',
                'leave_type_one_more' => $leave_data->leave_type ?? '',
                'title' =>  $leave_data->title ?? '',
                'start_date' => Carbon::parse($leave_data->start_date)->format('F jS, Y'),
                'end_date' => Carbon::parse($leave_data->end_date)->format('F jS, Y'),
                'details' => $leave_data->details ?? [],
                'designation' => $leave_data->user->profile->getDesignation->name ?? '',
                'emp_id' => $leave_data->user->profile->emp_id ?? '',
                'monthlyAppliedLeaveArr' => $monthlyAppliedLeaveArr,
                'leaveBalanceArr' => $leaveBalanceArr,
                'leave_type_data' => $leave_type_data,
                'leave_status' => $leave_data->status->name ?? '',
                'reply_msg' => $reply_msg ?? null,
                'reply_file' => $reply_file ?? null,
                'applied_leave_user_attached_file' => $applied_leave_user_attached_file ?? null,
                'modified_status' =>  $modified_status ?? 0,
                'applied_details' =>  $applied_details ?? 0,
                'leave_days' => $leave_days ?? 0,

            );
        }


        $leave_start_date_sub =  ' < ' . Carbon::parse($leave_data->start_date)->format('F jS') . ' > ';
        Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email, $info, $timeoff_mail, $notify_type, $members_email, $self_reply, $leave_applicant_name, $leave_start_date_sub) {

            $subject = $leave_applicant_name . ' : ' . $info['info'] . $leave_start_date_sub;

            // if($members_email!=''){
            //     $receiver_email = $timeoff_mail;
            // }else{

            // }
            // $message->to($receiver_email);
            // if( $receiver_email != $timeoff_mail)
            // {
            //     $message->cc([$timeoff_mail]);
            // }



            if ($notify_type == 'Leave') {
                $message->from($sender_email);
                $message->to($receiver_email);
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


    public function headerListForLeaveCSV_XLS_export()
    {

        $return_arr =  [
            'Name',
            'Employee ID',
            'Shift Type',
            'Shift Time',
            'Total Payable Days',
            'Total Late Count',
            //'Total Late Dates',
            //'Total Deducted Days For Late',
            'Allocated CL',
            'Allocated SL',
            'Balanced CL',
            'Balanced SL',
            'Total CL Taken',
            'Total CL Taken Dates',
            'Total SL Taken',
            'Total SL Taken Dates',
            'Total LWP Taken',
            'Total LWP Taken Dates',
            'Total ULWP Taken',
            'Total ULWP Taken Dates',
        ];

        $fixed_col_length = count($return_arr);

        $Arr = [
            'fixed_col_length'  => $fixed_col_length,
            'col_array' => $return_arr
        ];

        return $Arr;
    }




    public function validateLeaveDateWithHolidayDate($leave_date, $holidays_dates, $holidaysCount, $probation_notice_status)
    {

        $status = true;
        $one_day_before_leave_date = Carbon::parse(Carbon::parse($leave_date)->subDays(1)->format('Y-m-d'));
        $one_day_after_leave_date =  Carbon::parse(Carbon::parse($leave_date)->addDays(1)->format('Y-m-d'));

        $holiday_conflict_date = [];

        if ($holidaysCount > 0) {
            foreach ($holidays_dates as $each_holiday) {

                if ($one_day_before_leave_date == $each_holiday || $one_day_after_leave_date == $each_holiday) {
                    array_push($holiday_conflict_date, $each_holiday->format('Y-m-d'));
                    $status = false;
                }
            }
        } else {
            $status = true;
        }


        $Arr = [
            'status'  => $status,
            'holiday_conflict_date' => $holiday_conflict_date
        ];

        return $Arr;
    }


    public function diff_in_month_btwn_two_dates($current_session_renewal_date, $confirmation_date)
    {

        $diff_in_years = (int)$current_session_renewal_date->year - (int)$confirmation_date->year;
        $month_diff = (int)$current_session_renewal_date->month - (int)$confirmation_date->month;
        $diff_in_months_common = $diff_in_years * 12 +  $month_diff;
        return  $diff_in_months_common;
    }
}
