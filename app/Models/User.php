<?php

namespace App\Models;

use DateTime;
use Carbon\Carbon;
// use Illuminate\Foundation\Auth\User as Authenticatable;
use App\Models\Note;
// use Jenssegers\Mongodb\Auth\User as Authenticatable;
use App\Models\Role;
use App\Models\Leave;
use App\Models\Waiver;
use App\Models\Address;
use App\Models\Comment;
use App\Models\Holiday;
use App\Models\Document;
use App\Models\Employee;
use Carbon\CarbonPeriod;
use App\Models\Attendance;
use App\Models\DailyUpdate;
use App\Models\ManageShift;
use App\Models\Notifications;
use App\Models\TmeOffRequest;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Support\Facades\Log;
use MongoDB\Laravel\Eloquent\Model;
use App\Models\AttendanceHoursSummary;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Illuminate\Notifications\Notifiable;
use MongoDB\Laravel\Eloquent\SoftDeletes;
use Illuminate\Contracts\Auth\MustVerifyEmail;


use MongoDB\Laravel\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// use Jenssegers\Mongodb\Eloquent\Model as Eloquent;

class User extends Authenticatable implements JWTSubject
{
    use HasApiTokens, HasFactory, Notifiable;





    use SoftDeletes;
    protected $connection = 'mongodb';
    protected $collections = "users";
    protected $dates = ['deleted_at'];


  protected $indexes = [
    ['key' => ['_id' => 1]],
    ['key' => ['first_name' => 1]],
    ['key' => ['last_name' => 1]],
    ['key' => ['email' => 1]],
];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
 

    public const IS_SADMIN = 1;
    public const IS_ADMIN = 2;
    // protected $with = ['profile'];
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'google_id',
        'role_id',
        'tenant_id',
        'in_meeting',
        'is_active',
        'remember_token',
    ];
    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        // 'password',
        'remember_token',
    ];
    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];
    // public function routeNotificationForSlack($notification)
    // {
    //     // return env('SLACK_URL');
    //     if (in_array($notification->getNotificationType(), ['work_anniversary', 'increments', 'Auto_Logout_Reminder', 'birthday'])) {
    //         return env('SLACK_NEW_URL');
    //     }
    //     return env('SLACK_URL');
    // if (\App::environment('production')) {
    //     // return 'https://hooks.slack.com/services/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';
    //     return 'https://hooks.slack.com/services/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';
    // }
    // if (\App::environment('development')) {
    //     return 'https://hooks.slack.com/services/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';
    // }
    // if (\App::environment('local')) {
    //     // return 'https://hooks.slack.com/services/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';
    //     return env('SLACK_URL');
    // }
    // }

    public function scopeAdmins($query)
    {
        return $query->whereHas('role', function ($q) {
            $q->where('access_level', 'full');
        });
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', '_id');
    }


    public function profile()
    {
        return $this->hasOne(Employee::class, 'user_id', '_id');
    }

    public function address()
    {
        return $this->hasOne(Address::class, 'user_id', '_id');
    }

    public function leaves()
    {
        return $this->hasMany(Leave::class, 'user_id', '_id');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id','role_id', '_id');
    }

    public function permissions()
    { 
         $role = $this->role()->first();
        if (!$role || empty($role->permissions)) {
            return collect();
        }
        return Permission::whereIn('_id', $role->permissions)->get();
    }
   public function hasAnyPermission(array $slugs): bool
    {
        return $this->permissions()->whereIn('slug', $slugs)->isNotEmpty();
    }
    public function hasPermission($slug): bool
    {
        return $this->permissions()->where('slug', $slug)->isNotEmpty();
    }

    public function hasAllPermissions()
    {
            $allPermissions = Permission::all()->pluck('id')->toArray();
            $userPermissions = $this->role()->first()->permissions;
            return array_diff($allPermissions, $userPermissions) === [];
     }

  
    public function updates()
    {
        return $this->hasMany(DailyUpdate::class, 'user_id', '_id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'user_id', '_id');
    }


    public function getRouteKeyName()
    {
        return '_id';
    }


    public function notifications()
    {
        return $this->morphMany(Notifications::class, 'notifiable');
    }

    public function comments()
    {
        return $this->hasMany(Document::class, 'user_id', '_id');
    }

    public function broadcasts()
    {
        return $this->hasMany(BroadCast::class, 'user_id', '_id');
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class, 'user_id', '_id');
    }

    // public function notes(){
    //     return $this->hasMany(Note::class,'user_id','_id');
    // }

    public function leaveBalance()
    {
        return $this->hasMany(BalancedLeaves::class, 'user_id', '_id');
    }

    public function scopeWithLeaveDateRange($query, $start_date, $end_date)
    {
        $carbon_start_date = Carbon::parse($start_date)->format("Y-m-d");
        $carbon_end_date = Carbon::parse($end_date)->format("Y-m-d");

        $query->with([
            'leaves' => function ($query) use ($carbon_start_date, $carbon_end_date) {
                $query->where('details.date', '>=', $carbon_start_date)
                    ->where('details.date', '<=', $carbon_end_date)
                    ->where('leave_status', 2);
            }
        ]);
    }

    public function scopeWithAttendanceDateRangeWithoutHoliday($query, $start_date, $end_date, $holiday_arr, $holidaysCount)
    {
        $carbon_start_date = Carbon::parse($start_date)->format("Y-m-d");
        $carbon_end_date = Carbon::parse($end_date)->format("Y-m-d");

        $query->with([
            'attendances' => function ($query) use ($carbon_start_date, $carbon_end_date, $holidaysCount, $holiday_arr) {
                $query->where('date', '>=', new DateTime($carbon_start_date))
                    ->where('date', '<=', new DateTime($carbon_end_date))
                    ->where('type', 'in')
                    ->where('shift', 'start');
                if ($holidaysCount > 0) {
                    $query->whereNotIn('date', $holiday_arr);
                }
            }
        ]);
    }



    public function approvedLeaves()
    {
        return $this->hasMany(Leave::class, 'user_id', '_id')->where('leave_status', 2);
    }

    public function rejectedLeaves()
    {
        return $this->hasMany(Leave::class, 'user_id', '_id')->where('leave_status', 4);
    }

    public function appliedLeaves()
    {
        return $this->hasMany(Leave::class, 'user_id', '_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id', '_id');
    }


    public function shiftTimes()
    {

        return $this->hasMany(ManageShift::class, 'user_id', '_id');
    }

    public function workSummary()
    {

        return $this->hasMany(AttendanceHoursSummary::class, 'user_id', '_id');
    }

    public function projectMembers()
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function projectManagers()
    {
        return $this->hasMany(ProjectManager::class);
    }



    //jwt methods
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'tenant_id' => $this->tenant_id,
            'role_id' => $this->role_id,
        ];
    }



    // public function createdProjectMilestones()
    // {
    //     return $this->hasMany(ProjectMilestone::class, 'created_by');
    // }

    // public function updatedProjectMilestones()
    // {
    //     return $this->hasMany(ProjectMilestone::class, 'updated_by');
    // }

    public function increments()
    {
        return $this->hasMany(Increment::class);
    }
}
