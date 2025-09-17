<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Events\AttendanceSummaryUpdated;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\SocialAuthController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\WorkModeController;
use App\Http\Controllers\Api\BroadcastController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\IncrementController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EarlyLeaveController;
use App\Http\Controllers\Api\DailyUpdateController;
use App\Http\Controllers\Api\DesignationController;
use App\Http\Controllers\Api\AttendanceDetailsController;




  Route::post('/google-login', [SocialAuthController::class, 'handleGoogleLogin']);
  Route::post('/google-email-login', [SocialAuthController::class, 'googleEmailLogin']);

  Route::post('/login', [SocialAuthController::class, 'login']);
  Route::post('/register', [SocialAuthController::class, 'register']);

  Route::group(['prefix' => 'auth'], function () {
      Route::post('forgot-password', [SocialAuthController::class, 'forgotPassword']);
      Route::post('reset-password', [SocialAuthController::class, 'resetPasswordApi']);
      Route::post('verify-token', [SocialAuthController::class, 'verifyToken']);
  });

Route::group(['middleware' => ['auth:api', 'tenant']], function () {
    Route::post('/logout', [SocialAuthController::class, 'logout']);
    //Tenanant Routes
    Route::apiResource('/tenants', TenantController::class);
    Route::post('/tenant-config', [TenantController::class, 'tenantConfig']);

    //Roles
    // Route::apiResource('roles',RoleController::class);
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:get_roles');
    Route::get('/roles/{role}', [RoleController::class, 'show'])->middleware('permission:view_roles');
    Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:create_roles');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:delete_roles');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:edit_roles');
    Route::get('get-role-permissons', [RoleController::class, 'getPermission']);
    Route::post('role-users', [RoleController::class, 'roleUsers'])->middleware('permission:role_users');
    Route::get('/get-roles-summary', [RoleController::class, 'getRoleSummary'])->middleware('permission:role_summary');
    Route::get('/get-current-user-permissions', [RoleController::class, 'getCurrentUserPermissions']);
    //Attendance Clock Routes
    Route::post('start-clock', [DashboardController::class, 'StartClock']);
    Route::post('stop-clock', [DashboardController::class, 'StopClock']);
    Route::get('break-button-messages', [DashboardController::class, 'breakButtonMessagesTenantSpecific']);
    Route::post('break-button-status', [DashboardController::class, 'breakButtonStatus']);
    Route::post("today-working-hours", [DashboardController::class, 'todayWorkingHours']);

    //Attendance Routes
    Route::get('/attendance-summary', [AttendanceDetailsController::class, 'workingHoursSummary']);
    Route::get('/total-member-status', [AttendanceDetailsController::class, 'totalMemberStatus']);
    Route::get('/present-members', [AttendanceDetailsController::class, 'presentMembersDetails']);
    Route::get('/absent-members', [AttendanceDetailsController::class, 'absentMembersDetails']);
    Route::get('/late-members', [AttendanceDetailsController::class, 'lateMembersDetails']);
    Route::get('/get-attendance-list', [AttendanceDetailsController::class, 'attendanceList'])->middleware('permission:view_attendance_list');
    Route::get('/get-monthly-attendance', [AttendanceDetailsController::class, 'getMonthlyAttendanceReport']);
    Route::get('attendance-details', [AttendanceDetailsController::class, 'attendanceDetails']);
    Route::get('user-attendance-details', [AttendanceDetailsController::class, 'userAttendanceDetails']);
    Route::get('/attendance/export-csv', [AttendanceDetailsController::class, 'exportAttendanceCsv']);
    Route::get('/attendance/export-csv/download', [AttendanceDetailsController::class, 'exportAttendanceCSVorXLS']);
    // routes/api.php
    Route::post('/update-meeting-status', [AttendanceDetailsController::class, 'updateMeetingStatus']);

  //Leaves Routes
    Route::get('/today-leave-list', [LeaveController::class, 'todayLeaveList'])->middleware('permission:view_leave_requests');
    Route::post('/apply-leave', [LeaveController::class, 'acceptSystemGeneratedLeave'])->middleware('permission:apply_leaves');
    Route::get('/get-leave-stats', [LeaveController::class, 'getLeaveDashboardStats'])->middleware('permission:view_leave_requests');
    Route::get('/department-wise-leave-stats', [LeaveController::class, 'departmentWiseLeaveCounts'])->middleware('permission:view_leave_requests');
    Route::apiResource('leaves', LeaveController::class);
    Route::get('/get-leave-types',[LeaveController::class, 'getLeaveTypes']);
    Route::get('/leave-balance', [LeaveController::class, 'getLeaveBalance']);
    Route::get('/balanced-leaves', [LeaveController::class, 'balanceLeaves']);
    Route::put('/update-leave-approval/{id}', [LeaveController::class, 'updateLeaveApproval'])
    ->middleware('permission:view_leave_requests_stats');
    Route::post("/modify-applied-leave-details", [LeaveController::class, 'modifyLeaveDetailsBeforeApprove']);
    Route::get("/leave-summary-details", [LeaveController::class, 'leaveSummaryDetails']);

    //Event Routes
    Route::get('/upcoming-events', [EventController::class, 'getUpcomingEvents']);
    // Broadcast
    Route::apiResource('/broadcast', BroadcastController::class);
    //Users
    Route::middleware('auto.permission')->apiResource('/users', UserController::class);
    Route::get('get-shift-list', [UserController::class, 'getShiftTimes']);
    Route::get('get-employee-list', [UserController::class, 'getEmployeeList'])->middleware('permission:view_users');
    Route::get('employee-id-generate', [UserController::class, 'employeeIdGenerater']);
    Route::get('/designations', [DesignationController::class, 'index']);
    Route::get('/get-monthly-insights',[UserController::class, 'userMonthlyInsights']);  

  Route::group(['middleware' => 'permission:create_users'], function () {
    Route::apiResource('work-modes', WorkModeController::class);
    Route::post('/designations', [DesignationController::class, 'store']);
    Route::get('get-reporters', [UserController::class, 'getReporters']);
    Route::get('employee-id-generate', [UserController::class, 'employeeIdGenerater']);
    Route::get('/locations', [LocationController::class, 'index']);
  });

    //Notification Routes
    Route::get("all-notifications", [DashboardController::class, 'allNotifications']);
    Route::get('mark-as-read', [DashboardController::class, 'markNotification']);

    //Increment Routes
    Route::apiResource('/increments', IncrementController::class);
    Route::post('/increments', [IncrementController::class, 'store'])->middleware('permission:create_increments');
    Route::delete('/increments/{increment}', [IncrementController::class, 'destroy'])->middleware('permission:delete_increments');
    Route::get('/increments-reminder', [IncrementController::class, 'getIncrementReminders'])->middleware('permission:view_increments');

    //Departments Routes
    Route::post('/create-department', [DepartmentController::class, 'create']);
    Route::get('/get-all-departments', [DepartmentController::class, 'fetchAllDepartments']);

    //Shift Routes
    Route::post('/apply-shift-change', [ShiftController::class, 'store'])->middleware('permission:apply_shifts');
    Route::get('/get-shiftchange-requests', [ShiftController::class, 'getAllShiftChangeRequests']);
    Route::get('/get-shiftchange-stats', [ShiftController::class, 'getShiftChangeStats']);
    Route::get('/department-wise-shiftchange-stats', [ShiftController::class, 'getDepartmentWiseShiftChangeStats']);
    Route::get('/view-shiftchange-requests/{id}', [ShiftController::class, 'getShiftChangeRequestById'])->middleware('permission:apply_shifts');
    Route::post('/cancel-shiftchange-requests', [ShiftController::class, 'cancelShiftChangeRequest'])->middleware('permission:apply_shifts');
    Route::put('/update-shift-change-requests/{id}', [ShiftController::class, 'updateShiftChangeRequest']);
    Route::put('/update-shift-status/{id}', [ShiftController::class, 'updateShiftStatus']);

    //Holidays Routes
    Route::post('/store-holidays', [HolidayController::class, 'store']);
    //Early Leave Routes
    Route::post('/apply-early-leave', [EarlyLeaveController::class, 'store'])->middleware('permission:apply_early_leaves');
    Route::get('/get-early-leave-requests', [EarlyLeaveController::class, 'getAllEarlyLeaveRequests']);
    Route::post('/cancel-early-leave-requests', [EarlyLeaveController::class, 'cancelEarlyLeaveRequest']);
    Route::put('/update-early-leave-request/{id}', [EarlyLeaveController::class, 'updateEarlyLeaveRequest'])->middleware('permission:early_leave_edit');
    Route::get("/get-shift-details", [EarlyLeaveController::class, 'getUserCurrentShiftDetails']);
    Route::get('/view-early-leave-request/{id}', [EarlyLeaveController::class, 'view'])->middleware('permission:view_early_leave_requests');
    Route::get('/early-leave-stats', [EarlyLeaveController::class, 'getEarlyLeaveStats'])->middleware('permission:view_early_leave_requests');
    Route::get('/department-wise-early-leave-stats', [EarlyLeaveController::class, 'getDepartmentWiseEarlyLeaveRequestStats'])->middleware('permission:view_early_leave_requests');
    Route::put('/update-early-leave-status/{id}', [EarlyLeaveController::class, 'update'])
      ->middleware('permission:edit_own_early_leaves');


       //daily Updates Routes
     Route::apiResource('/daily-updates', DailyUpdateController::class);
    //office locations
    Route::get('/locations/{location}', [LocationController::class, 'show']);
    Route::put('/locations/{location}', [LocationController::class, 'update']);
    Route::post('/locations', [LocationController::class, 'store']);
    Route::delete('/locations/{location}', [LocationController::class, 'destroy']);


   //For All Routes
  Route::get('/endpoints', function () {
    $routes = Route::getRoutes();
    $endpoints = [];
    foreach ($routes as $route) {
      $methods = array_filter($route->methods(), fn($method) => $method !== 'HEAD');
      $method = count($methods) > 0 ? array_values($methods)[0] : $route->methods()[0];
      $controller = $route->getActionName();
      if ($controller === 'Closure') {
        $controller = 'Closure (anonymous function)';
      }
      $endpoints[] = [
        'method' => $method,
        'path' => $route->uri(),
        'controller' => $controller,
      ];
    }

    return response()->json($endpoints);
  });
});


