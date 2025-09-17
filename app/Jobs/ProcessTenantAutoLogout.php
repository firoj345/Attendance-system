<?php
namespace App\Jobs;

use App\Models\User;
use App\Models\Holiday;
use App\Models\Attendance;
use App\Models\TenantConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Notifications\Notifications;
use Illuminate\Queue\SerializesModels;
use App\Models\DailyAutoLogoutReminder;
use App\Services\RolePermissionService;
use Illuminate\Queue\InteractsWithQueue;
use App\Events\RealTimeMessageNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Http\Controllers\Api\DashboardController;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Notification;

class ProcessTenantAutoLogout implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $tenantId;

    public function __construct($tenantId)
    {
        $this->tenantId = $tenantId;
    }

    public function handle( \Illuminate\Http\Request $request)
    {
        $today = Carbon::today();
        $dateString = $today->format('Y-m-d');

        $config = TenantConfig::where('tenant_id', $this->tenantId)->first();
        if (!$config) {
            return;
        }
        $isHoliday = Holiday::where('tenant_id', $this->tenantId)
        ->where('status', true)
        ->where('start_date', '<=', $today->endOfDay())
        ->where('end_date', '>=', $today->startOfDay())
        ->exists();
        if ($isHoliday) return;

        $users = User::with('profile')
            ->where('tenant_id', $this->tenantId)
            ->where('is_active', true)
            ->get();

        foreach ($users as $user) {
            DB::transaction(function () use ($user, $today, $dateString, $config) {
                $login = Attendance::where('tenant_id', $this->tenantId)
                    ->where('user_id', $user->id)
                    ->whereDate('created_at', $today)
                    ->where('type', 'in')
                    ->where('shift', 'start')
                    ->latest()
                    ->first();
                $attendance_common_id =  $login['attendance_id']??'';
                if (!$login) return;

                $logoutExists = Attendance::where('tenant_id', $this->tenantId)
                    ->where('user_id', $user->id)
                    ->whereDate('created_at', $today)
                    ->where('type', 'out')
                    ->where('shift', 'over')
                    ->where('attendance_id', $login->attendance_id)
                    ->exists();
                if ($logoutExists) return;
                $autoClockOutTime = $config->auto_clock_out_time ?? 0;

                if ($autoClockOutTime && Carbon::now()->greaterThanOrEqualTo($autoClockOutTime)) {
                    $attendance = Attendance::create([
                        "user_id"       => $user->id,
                        "tenant_id"     => $this->tenantId,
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

                    DailyAutoLogoutReminder::create([
                        "tenant_id"     => $this->tenantId,
                        "user_id"       => $user->id,
                        "date"          => $dateString,
                        "attendance_id" => $login->attendance_id,
                        "message"       => "Auto clock-out for {$user->first_name} {$user->last_name}",
                    ]);

                    // notifications here...
                }
            });
        }
    }
}
