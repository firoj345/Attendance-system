<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Tenant;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Http\Requests\TenantConfigRequest;

class TenantController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index() {}

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        if (auth('api')->user()->role_id != 1) {
            return response()->json([
                'success' => false,
                'message' => "You don't have tenant adding permissions",
            ]);
        }
        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'admin_email' => 'required|email|unique:users,email',
            'admin_password' => 'required|string|min:8',
            'admin_first_name' => 'required|string|max:255',
            'admin_last_name' => 'required|string|max:255',
        ]);

        $tenant = Tenant::create([
            'company_name' => $validated['company_name'],
            'status' => 'active',
        ]);
        $user = User::create([
            'first_name' => $validated['admin_first_name'],
            'last_name' => $validated['admin_last_name'],
            'email' => $validated['admin_email'],
            'password' => Hash::make($validated['admin_password']),
            'role_id' => $request->input('role_id', User::IS_ADMIN),
            'tenant_id' => $tenant->_id,
        ]);

        $tenant->admin_id = $user->_id;
        $tenant->save();

        return response()->json([
            'message' => 'Tenant created successfully',
            'tenant' => $tenant,
            'admin' => $user,
        ], 201);
    }


    public function tenantConfig(TenantConfigRequest $request)
    {
        $tenantId = Auth::user()->tenant_id;

        $config = [];


        if ($request->has('shift_type')) {
            $config['shift_type'] = $request->shift_type; // e.g., ['day', 'night']
        }
        if ($request->has('employee_type_rules')) {
            $config['employee_type_rules'] = [
                'probation_period_days' => (int) ($request->employee_type_rules['probation_period_days'] ?? 0),
                'notice_period_days' => (int) ($request->employee_type_rules['notice_period_days'] ?? 0),
            ];
        }
        $hasShort = $request->has('short_break_duration_min');
        $hasLong = $request->has('long_break_duration_min');
        $hasRestroom = $request->has('restroom_break');

        if ($hasShort || $hasLong || $hasRestroom) {
            $config['breaks'] = [
                'short' => [
                    'enabled' => $hasShort,
                    'duration' => (int) ($request->short_break_duration_min ?? 0),
                ],
                'long' => [
                    'enabled' => $hasLong,
                    'duration' => (int) ($request->long_break_duration_min ?? 0),
                ],
                'restroom' => [
                    'enabled' => $hasRestroom,
                    'duration' => (int) ($request->restroom_break_duration_min ?? 0),
                    'max_allow' => (int) ($request->max_allow_restroom ?? 0),
                ],
                'max_daily_break_minutes' => (int) ($request->max_daily_break_minutes ?? 0)
            ];
        } elseif ($request->has('break_duration_min')) {

            $config['breaks'] = [
                'single' => [
                    'enabled' => true,
                    'duration' => (int) $request->break_duration_min
                ],
                'max_daily_break_minutes' => (int) ($request->max_daily_break_minutes ?? 0)
            ];
        }
        
        $config['thresholds'] = [
            'details' => []
        ];
        
        if ($config['thresholds']['enabled']) {
           $config['thresholds']['details']['grace_period'] = (int) $request->input('grace_period', 0);
           $config['thresholds']['details']['half_day_threshold'] = (int) $request->input('half_day_threshold', 0);
           $config['thresholds']['details']['full_day_threshold'] = (int) $request->input('full_day_threshold', 0);
        }
        if ($request->has('weekly_offs')) {
            $config['weekly_offs'] = $request->weekly_offs;
        }
        if ($request->has('salary_hold_day')) {
            $config['salary_hold_rule'] = [
                'enabled' => true,
                'hold_after_days' => (int) $request->salary_hold_day,
            ];
        }

        if ($request->has('leave_types')) {
            $config['leave_types'] = $request->leave_types;
        }

        $config['hours'] = [];
        if ($request->has('session_hours') || $request->has('working_hours')) {
            if ($request->has('session_hours')) {
                $config['hours']['session_hours'] = $request->session_hours;
            }
            if ($request->has('working_hours')) {
                $config['hours']['working_hours'] = $request->working_hours;
            }
        } else {
            $config['hours'] = $request->input('hours');
        }

        TenantConfig::updateOrInsert(
            ['tenant_id' => $tenantId],
            [
                'config' => $config,
                'updated_at' => now(),
                'created_at' => now()
            ]
        );

        return $this->successResponse([
            'success' => true,
            'message' => 'Tenant configuration saved successfully',
            'data' => $config
        ]);
    }


    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
