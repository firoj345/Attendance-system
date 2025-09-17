<?php

namespace App\Http\Controllers;


use Carbon\Carbon;
use App\Models\User;
use App\Models\Leave;
use App\Models\Tenant;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\BalancedLeaves;
use Illuminate\Support\Facades\Log;
use App\Notifications\Notifications;
use App\Services\RolePermissionService;
use Illuminate\Support\Facades\Notification;
use App\Models\YearlyLeaveBalanceResetReminder;

class LeaveBalanceResetController extends Controller
{
    protected $rolePermissionService;

    public function __construct(RolePermissionService $rolePermissionService)
    {
        $this->rolePermissionService = $rolePermissionService;
    }

    private function checkingLeaveStartAndEndBetweenYearEnding(User $user, TenantConfig $tenantConfig)
    {
        $renewalMonth = $tenantConfig->fiscal_year_start_month ?? 4;
        $year = date("Y");
        $renewal_start_date = $year . '-' . $renewalMonth . '-01';

        $leaveTypes = collect($tenantConfig->config['leave_types'] ?? []);
        $deducted_balance_leave_arr = [];
        foreach ($leaveTypes as $leaveType) {
            $deducted_balance_leave_arr[$leaveType['name']] = 0;
        }
        if (!$leaveTypes->firstWhere('name', 'LWP')) {
            $deducted_balance_leave_arr['LWP'] = 0;
        }

        $leaves = Leave::where(["leave_status" => 2, "user_id" => $user->id])
            ->where('details.date', '>=', $renewal_start_date)
            ->get();

        foreach ($leaves as $leave) {
            $leave_details = $leave->details;
            foreach ($leave_details as $each_day_leave) {
                $each_session_value = $each_day_leave['session'] == 'FULL DAY' ? 1 : 0.5;
                $type = $each_day_leave['type'];
                if (isset($deducted_balance_leave_arr[$type])) {
                    $deducted_balance_leave_arr[$type] += $each_session_value;
                }
            }
        }

        $status = 0;
        foreach ($deducted_balance_leave_arr as $leaveCount) {
            if ($leaveCount > 0) {
                $status = 1;
                break;
            }
        }

        if ($status == 1) {
            return ['status' => 1, 'deducted_leaves' => $deducted_balance_leave_arr];
        } else {
            return ['status' => 0, 'deducted_leaves' => []];
        }
    }

    public function store(Request $request)
    {
        $date_today = date("d-m-Y");
        $current_date = Carbon::now();


        $tenants = Tenant::all();

        foreach ($tenants as $tenant) {
            $tenantId = $tenant->_id;


            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            if (!$tenantConfig) {
                continue; // skip tenant if no config
            }

            $leaveAccrualRules = $tenantConfig->config['leave_accrual_rules'] ?? [];
            $leaveTypes = collect($tenantConfig->config['leave_types'] ?? []);

            $calculateAccruedLeaves = function ($empStatus) use ($leaveTypes, $leaveAccrualRules, $tenantConfig) {
                $accruedLeaves = [];
                $rules = $leaveAccrualRules[$empStatus] ?? ['multipliers' => []];
                foreach ($leaveTypes as $leaveType) {
                    $leaveName = $leaveType['name'];
                    $multiplier = $rules['multipliers'][$leaveName] ?? 0;
                    $maxDays = $leaveType['max_days'] ?? 0;
                    $accruedLeaves[$leaveName] = min($maxDays, $multiplier * 12);
                }
                if (!isset($accruedLeaves['LWP'])) {
                    $accruedLeaves['LWP'] = $tenantConfig->config['lwp_max'] ?? 30;
                }
                return $accruedLeaves;
            };


            $usersWithoutAllPermissions = User::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->get()
                ->filter(function ($user) {
                    return !$this->rolePermissionService->userHasAllPermissions($user);
                });

            foreach ($usersWithoutAllPermissions as $user) {
                $flag = false;

                if (isset($user->profile)) {
                    $empStatus = $user->profile->emp_status;

                    if ($empStatus === 'Confirm') {
                        $confirmation_date = $this->parseDate($user->profile->confirmation_date) ??
                            $this->parseDate($user->profile->joining_date)->addMonths(6);

                        if ($confirmation_date <= $current_date) {
                            $response = $this->checkingLeaveStartAndEndBetweenYearEnding($user, $tenantConfig);

                            $balancedLeavesArr = $calculateAccruedLeaves('Confirm');

                            if ($response['status'] == 1) {
                                $deducted_leaves_arr = $response['deducted_leaves'];
                                foreach ($deducted_leaves_arr as $type => $count) {
                                    if (isset($balancedLeavesArr[$type])) {
                                        $balancedLeavesArr[$type] = max(0, $balancedLeavesArr[$type] - $count);
                                        $balancedLeavesArr[$type] = $this->is_decimal($balancedLeavesArr[$type]) ? $balancedLeavesArr[$type] : intval($balancedLeavesArr[$type]);
                                    }
                                }
                            }

                            $prev_bal_leave = BalancedLeaves::where('user_id', $user->_id)
                                ->where('emp_status', $empStatus)->first();


                            BalancedLeaves::where('user_id', $user->_id)->where('emp_status', $empStatus)
                                ->update([
                                    'previous_year_allocated_leaves' => $prev_bal_leave->allocated_leaves ?? [],
                                    'previous_year_balanced_leaves' => $prev_bal_leave->balanced_leaves ?? [],

                                    'allocated_leaves' => $prev_bal_leave->next_year_leaves ?? $calculateAccruedLeaves('Confirm'),
                                    'balanced_leaves' => $prev_bal_leave->next_year_balance ?? $calculateAccruedLeaves('Confirm'),

                                    'next_year_leaves' => $calculateAccruedLeaves('Confirm'),
                                    'next_year_balance' => $calculateAccruedLeaves('Confirm'),

                                    'session_year' => $current_date->addYear()->year,
                                ]);

                            $flag = true;
                        }
                    } elseif ($empStatus === 'Notice period' || $empStatus === 'Probation period') {
                        $flag = true;
                    }
                }

                if ($flag) {
                    $reminder = YearlyLeaveBalanceResetReminder::create([
                        "user_id" => $user->id,
                        "date" => $date_today,
                        "message" => "Leave Balance Reset done on $date_today by klizos!",
                    ]);

                    $notify_type = "Leave Balance Reset Reminder";
                    $notify_type_details_id = $reminder->_id;

                    $info = [
                        "first_name" => $user->first_name,
                        "last_name" => $user->last_name,
                        "photo" => $user->profile->photo ?? '',
                        "info" => $reminder->message,
                        "notify_type" => $notify_type,
                        "notify_type_details_id" => $notify_type_details_id,
                    ];

                    try {
                        $superiors = $this->rolePermissionService->getUsersWithAllPermissions();
                        $merged = $superiors->merge([$user]);

                        Notification::send($merged, new Notifications($info));
                        broadcast(new \App\Events\RealTimeMessageNotification("noti", $notify_type, $notify_type_details_id, now()))->toOthers();
                    } catch (\Throwable $e) {
                        Log::error("Failed to send notification for user {$user->id}: " . $e->getMessage());
                    }
                }
            }
        }

        return response()->json([
            'message' => 'Leave balance reset process completed for all tenants.',
            'success' => true,
        ]);
    }


    private function is_decimal($val)
    {
        return is_numeric($val) && floor($val) != $val;
    }

    private function parseDate($date)
    {
        if (empty($date) || $date === 'null' || $date === 'undefined') {
            return null;
        }
        return Carbon::parse($date);
    }
}
