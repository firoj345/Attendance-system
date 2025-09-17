<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\Role;
use App\Models\User;
use App\Models\Tenant;
use App\Models\Holiday;
use App\Models\Settings;
use App\Models\Attendance;
use App\Models\AutoClockOut;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use App\Models\DailyAutoLogoutReminder;
use App\Services\RolePermissionService;
use App\Http\Controllers\Api\DashboardController;
use Illuminate\Support\Facades\Notification;

class AutoClockOutController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */

    public function store(Request $request)
    {
        $tenantIds = TenantConfig::pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            \App\Jobs\ProcessTenantAutoLogout::dispatch($tenantId);
        }

        return response()->json([
            'message' => "Auto clock-out jobs dispatched",
            'success' => true,
        ]);
    }


    public function store(Request $request)
        {
            $today = Carbon::today();
            $dateString = $today->format('Y-m-d');
            $executedFor = [];

            $tenantConfigs = TenantConfig::all();

            foreach ($tenantConfigs as $config) {
                $tenantId = $config->tenant_id;
                $autoLogoutUsers = [];

                $isHoliday = Holiday::where('tenant_id', $tenantId)
                    ->where('status', true)
                    ->where('start_date', '<=', $today->endOfDay())
                    ->where('end_date', '>=', $today->startOfDay())
                    ->exists();

                if ($isHoliday) {
                    continue;
                }
                $users = User::with('profile')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->get();

                foreach ($users as $user) {
                    $login = Attendance::where('tenant_id', $tenantId)
                        ->where('user_id', $user->id)
                        ->whereDate('created_at', $today)
                        ->where('type', 'in')
                        ->where('shift', 'start')
                        ->latest()
                        ->first();
                     $attendance_common_id =  $login['attendance_id']??'';
                    if (!$login) {
                        continue;
                    }
                    $logoutExists = Attendance::where('tenant_id', $tenantId)
                        ->where('user_id', $user->id)
                        ->whereDate('created_at', $today)
                        ->where('type', 'out')
                        ->where('shift', 'over')
                        ->where('attendance_id', $login->attendance_id)
                        ->exists();

                    if ($logoutExists) {
                        continue;
                    }
                    $cutoffTime = null;
                    $autoClockOutGrace = $config->auto_clock_out_grace ?? 0;
                   if ($user->profile->custom_start_time && $user->profile->custom_end_time) {
                        $cutoffTime = Carbon::parse($user->profile->custom_end_time);
                        $startTime  = Carbon::parse($user->profile->custom_start_time);

                        if ($cutoffTime->lessThan($startTime)) {
                            $cutoffTime->addDay();
                        }
                    }
           
                    if ($cutoffTime) {
                      $cutoffWithGrace = $cutoffTime->copy()->addMinutes($autoClockOutGrace);
                    if (Carbon::now()->greaterThanOrEqualTo($cutoffWithGrace)) {
                        $attendance = Attendance::create([
                            "user_id"       => $user->id,
                            "tenant_id"     => $tenantId,
                            "logout_by"     => "Auto",
                            "type"          => "out",
                            "time"          => Carbon::now()->timestamp,
                            "date"          => $dateString,
                            "shift"         => "over",
                            "message"       => "Auto Clocking out",
                            "attendance_id" => $login->attendance_id,
                        ]);


                        $request->merge(["attendance_id"=>$attendance_common_id,'id'=> $user->id,'method' => 'cron_logout']);
                         (new DashboardController)->attendanceHoursSummary($request);
                        $reminder = DailyAutoLogoutReminder::create([
                            "tenant_id"     => $tenantId,
                            "user_id"       => $user->id,
                            "date"          => $dateString,
                            "attendance_id" => $login->attendance_id,
                            "message"       => "Auto clock-out for {$user->first_name} {$user->last_name} at {$cutoffTime->format('H:i')}",
                        ]);

                        // 🔔 Notify
                        $reporters = User::where('tenant_id', $tenantId)
                            ->whereIn('_id', (array) $user->profile->reporter)
                            ->get();

                        $superiors = (new RolePermissionService())->getUsersWithAllPermissions()
                            ->where('tenant_id', $tenantId);

                        $notifyUsers = $superiors->merge($reporters);

                        $info = [
                            "first_name" => $user->first_name,
                            "last_name"  => $user->last_name,
                            "photo"      => $user->profile->photo ?? '',
                            "info"       => $reminder->message,
                            "notify_type" => "Auto Logout Reminder",
                            "user_id"    => $user->id,
                            "notify_type_details_id" => $attendance->_id,
                        ];

                        Notification::send($notifyUsers, new \App\Notifications\Notifications($info));

                        broadcast(new \App\Events\RealTimeMessageNotification(
                            "noti",
                            "Auto Logout Reminder",
                            $attendance->_id,
                            now()
                        ))->toOthers();

                        $autoLogoutUsers[] = $user;
                    }
                }
                }

                $executedFor[] = [
                    'tenant_id' => $tenantId,
                    'count'     => count($autoLogoutUsers),
                ];
            }
            return response()->json([
                'message' => "Auto clock-out executed for all tenants",
                'success' => true,
                'results' => $executedFor,
            ]);
        }



    /**
     * Display the specified resource.
     */
    public function show(AutoClockOut $autoClockOut)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(AutoClockOut $autoClockOut)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, AutoClockOut $autoClockOut)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(AutoClockOut $autoClockOut)
    {
        //
    }
}
