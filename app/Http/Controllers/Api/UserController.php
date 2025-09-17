<?php

namespace App\Http\Controllers\Api;

use Exception;
use Carbon\Carbon;
use App\Models\Role;
use App\Models\User;
use App\Models\Address;
use App\Models\Document;
use App\Models\Employee;
use App\Models\WorkMode;
use Carbon\CarbonPeriod;
use App\Models\ShiftType;
use App\Models\Permission;
use App\Models\CustomShift;
use App\Models\Designation;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\ProjectMember;
use App\Models\ProjectManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use App\Http\Requests\AddEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;




class UserController extends Controller
{

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }




    public function store(AddEmployeeRequest $request)
    {

        $Authuser = Auth::user();
        $tenantId = $Authuser->tenant_id;
        $session = DB::getMongoClient()->startSession();
        $session->startTransaction();
        try {
            $role_id = Role::where('name', $request->role)->value('role_id');
            if (auth('api')->user()->role_id >= $role_id) {
                return response()->json([
                    'success' => false,
                    'message' => "Insufficient permission to assign this role",
                ], 403);
            }

            $designation_name_ucwords =  ucwords(trim($request->designation));
            $designation = Designation::where("name",  $designation_name_ucwords)->value('designation_id');
            if ($designation == null) {
                $request->merge(["designation_name" =>  $designation_name_ucwords]);
                $designationController =  new DesignationController;
                $resCreateDesignation = $designationController->store($request);

                $designation = Designation::where("name", $designation_name_ucwords)->value('designation_id');
            }

            $photoPath = null;
            if ($request->hasFile('photo')) {
                $request->validate([
                    'photo' => 'image|mimes:jpg,jpeg,png|max:5120'
                ]);
                $file = $request->file('photo');
                $filename = uniqid('profile_') . '.' . $file->getClientOriginalExtension();
                $storedPath = $file->storeAs('profiles', $filename, 'public');
                $photoPath = url('storage/' . $storedPath);
            }

            $user = User::create([
                'first_name' => $request->first_name,
                'last_name' => $request->last_name ?? '',
                'email' => $request->login_email,
                'role_id' => $role_id,
                'tenant_id' => $tenantId,
                'is_active' => strtolower($request->employee_status) === 'active',
                'password' => bcrypt($request->temporary_password ?? 'Temp@1234'),
            ]);

            $reporterList = (array)json_decode(($request->input('reporters')), true);
            $reporterIds = [];
            foreach ($reporterList as $reporter) {
                array_push($reporterIds, $reporter['id']);
            }
            $workmode = WorkMode::where('name', $request->work_mode)->value('modeid');

            $profile = Employee::create([
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'photo' =>  $photoPath ?? "",
                'personal_email' => $request->personal_email,
                'official_email' => $request->official_email,
                'designation' => $designation,
                'department_id'  => $request->department,
                'shift_type' =>  $request->shift_type,
                'custom_start_time' => $request->shift_in,
                'custom_end_time' => $request->shift_out,
                'work_mode' => $workmode,
                'joining_date' => $request->joining_date,
                'emp_status'   => $request->employee_type,
                'confirmation_date' => $request->confirmation_date ?? '',
                'notice_period_start_date' => $request->notice_period_start_date ?? '',
                'notice_period_end_date' => $request->notice_period_end_date ?? '',
                'dob' => $request->date_of_birth,
                'gender' => $request->gender,
                'emp_id' => $request->employee_id,
                'blood_group' => $request->blood_group,
                'reporter' =>  $reporterIds,
                'office_location' => $request->office_location,
            ]);


            $this->updateAddressSection($request, $user->id, $tenantId);

            $this->updateDocument($request, $user->id, 'resume_cv');
            $this->updateDocument($request, $user->id, 'id_proof');
            $this->updateDocument($request, $user->id, 'offer_letter');

            $request->merge(['userId' => $user->id]);
            (new LeaveController)->balanceLeaves($request);


            $shiftRequest = new Request([
                'user_id' => $user->id,
                'custom_shift_start' => $request->shift_in,
                'custom_shift_end' => $request->shift_out,
                'shiftType' => $shiftType,
            ]);
            (new ProfileController)->updateManageShifts($shiftRequest);

            $session->commitTransaction();

            return response()->json([
                'success' => true,
                'message' => 'Employee successfully added!',
                'user_id' => $user->id,
            ]);
        } catch (\Exception $e) {
            $session->abortTransaction();

            return response()->json([
                'success' => false,
                'message' => 'Failed to create employee.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }




    private function updateDocument($request, $userId, $field)
    {
        if ($request->hasFile($field)) {
            // Find existing document
            $existingDoc = Document::where('user_id', $userId)->where('type', $field)->first();

            if ($existingDoc && $existingDoc->path) {
                $oldPath = str_replace(Storage::url(''), '', $existingDoc->path);
                if (Storage::disk('public')->exists($oldPath)) {
                    Storage::disk('public')->delete($oldPath);
                }
            }
            $file = $request->file($field);
            $filename = $userId . '_' . $field . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs("documents", $filename, 'public');
            Document::updateOrCreate(
                ['user_id' => $userId, 'type' => $field],
                ['path' => Storage::url($path)]
            );
        }
    }

    private function updateAddressSection(Request $request, $userId, $tenantId)
    {
        $isSame = $request->has('isPermanent') && $request->isPermanent;

        $address = [
            'user_id' => $userId,
            'tenant_id' => $tenantId,
            'is_same' => $isSame,
            'current_address' => [
                'flat'     => $request->flat,
                'area'     => $request->area,
                'landmark' => $request->landmark,
                'pincode'  => $request->pincode,
                'city'     => $request->city,
                'state'    => $request->state,
                'phone' => $request->phone_number,
                'whatsapp_number' => $request->whatsapp_number,
                'emergency_contact_name' => $request->emergency_contact_name,
                'emergency_contact_number' => $request->emergency_contact_number,
            ],
            'permanent_address' => $isSame ? [
                'flat'     => '',
                'area'     => '',
                'landmark' => '',
                'pincode'  => '',
                'city'     => '',
                'state'    => '',
            ] : [
                'flat'     => $request->permanent_flat,
                'area'     => $request->permanent_area,
                'landmark' => $request->permanent_landmark,
                'pincode'  => $request->permanent_pincode,
                'city'     => $request->permanent_city,
                'state'    => $request->permanent_state,
            ],
        ];

        Address::updateOrCreate(["user_id" => $userId], $address);
    }




    public function employeeIdGenerater(Request $request)
    {

        $allEmpIDS = Employee::select('emp_id', 'user_id')->where('emp_id', "like", "KLIZOS-%")->orWhere('emp_id', "like", "KLZ-%")->get();
        $maxNumber = 0;
        foreach ($allEmpIDS as $item) {
            $emp_id = $item->emp_id ?? '';
            $emp_IDArr = explode('-', $emp_id);
            $idNum =  $emp_IDArr[1];
            if (is_numeric($idNum) == 1) {
                if ($idNum > $maxNumber) {
                    $maxNumber = $emp_IDArr[1];
                }
            }
        }
        $employeeId = "KLZ-" . ($maxNumber + 1);

        return $this->successResponse($employeeId, 'Employee ID Generated Successfully', 200);
    }


    public function getShiftTimes(Request $request)
    { {
            $tenantConfig = TenantConfig::where('tenant_id', $request->user()->tenant_id)->first();
            if (!$tenantConfig || empty($tenantConfig['config']['shift_type'])) {
                return response()->json(['error' => 'No shift configuration found'], 404);
            }
            $shiftTypes = array_keys($tenantConfig['config']['shift_type']);
            return $this->successResponse(['shift_types' => $shiftTypes, 'shifts' => $tenantConfig['config']['shift_type']], 'Shift times retrieved successfully', 200);
        }
    }

    public function show($userId)
    {
        try {
            $user = User::with([
                'profile.getDesignation',
                'profile.department',
                'profile.getShift',
                'profile.getModeType',
                'role:role_id,name',
                'address',
                'documents',
            ])->findOrFail($userId);

            if (!$user->profile) {
                return $this->errorResponse('Employee profile not found', 404);
            }

            $documents = Document::where('user_id', $userId)->get()->keyBy('type');

            $reporters = User::whereIn("_id", $user->profile->reporter)->get();
            $reportersData = $reporters->map(function ($rep) {
                return [
                    'id' => $rep->_id,
                    'name' => $rep->first_name . ' ' . $rep->last_name,
                    'email' => $rep->email
                ];
            });


            return response()->json([
                'statusCode' => 200,
                'success' => true,
                'message' => 'Employee retrieved successfully',
                'data' => [
                    'user' => [
                        'first_name' => $user->first_name,
                        'last_name' => $user->last_name,
                        'login_email' => $user->email,
                        'active_status' => $user->is_active,
                        'role_id' => $user->role_id,
                        'role' => $user->role->name ?? '',
                    ],
                    'profile' => [
                        'emp_id' => $user->profile->emp_id,
                        'personal_email' => $user->profile->personal_email,
                        'official_email' => $user->profile->official_email,
                        'photo' => $user->profile->photo,
                        'designation' => $user->profile->getDesignation->name ?? '',
                        'designation_id' => $user->profile->designation,
                        'department_id' => $user->profile->department_id,
                        'dob' => $user->profile->dob,
                        'gender' => $user->profile->gender,
                        'joining_date' => $user->profile->joining_date,
                        'confirmation_date' => $user->profile->confirmation_date,
                        'notice_period_start_date' => $user->profile->notice_period_start_date,
                        'notice_period_end_date' => $user->profile->notice_period_end_date,
                        'blood_group' => $user->profile->blood_group,
                        'office_location' => $user->profile->office_location,
                        'shift_in' => $user->profile->custom_start_time,
                        'shift_out' => $user->profile->custom_end_time,
                        'work_mode' => $user->profile->getModeType->name ?? '',
                        'employee_type' => $user->profile->emp_status,
                        'reporters' => $reportersData,
                    ],
                    'address' => $user->address ?? [],
                    'documents' => [
                        'resume_cv' => $documents['resume_cv']->path ?? '',
                        'id_proof' => $documents['id_proof']->path ?? '',
                        'offer_letter' => $documents['offer_letter']->path ?? '',
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching employee data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateEmployeeRequest $request, User $user)
    {
        $Authuser = Auth::user();
        $tenantId = $Authuser->tenant_id;

        // Check if user belongs to the same tenant
        if ($user->tenant_id !== $tenantId) {
            return response()->json([
                'success' => false,
                'message' => 'Employee not found.',
            ], 404);
        }

        $session = DB::getMongoClient()->startSession();
        $session->startTransaction();

        try {
            $employee = Employee::where('user_id', $user->id)->first();
            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Employee profile not found.',
                ], 404);
            }

            // Role validation
            $role_id = Role::where('name', $request->role)->value('role_id');

            // Handle designation
            $designation_name_ucwords = ucwords(trim($request->designation));
            $designation = Designation::where("name", $designation_name_ucwords)->value('designation_id');
            if ($designation == null) {
                $request->merge(["designation_name" => $designation_name_ucwords]);
                $designationController = new DesignationController;
                $resCreateDesignation = $designationController->store($request);
                $designation = Designation::where("name", $designation_name_ucwords)->value('designation_id');
            }

            $photoPath = $employee->photo;
            if ($request->hasFile('photo')) {
                $request->validate([
                    'photo' => 'image|mimes:jpg,jpeg,png|max:2048'
                ]);

                // Delete old photo if exists
                if ($employee->photo && $employee->photo !== "") {
                    $oldPhotoPath = str_replace(url('storage/'), '', $employee->photo);
                    if (Storage::disk('public')->exists($oldPhotoPath)) {
                        Storage::disk('public')->delete($oldPhotoPath);
                    }
                }

                $file = $request->file('photo');
                $filename = uniqid('profile_') . '.' . $file->getClientOriginalExtension();
                $storedPath = $file->storeAs('profiles', $filename, 'public');
                $photoPath = url('storage/' . $storedPath);
            }

            $reporterList = (array)json_decode(($request->input('reporters')), true);
            $reporterIds = [];
            foreach ($reporterList as $reporter) {
                array_push($reporterIds, $reporter['id']);
            }


            // Update User
            $user->update([
                'first_name' => $request->first_name,
                'last_name' => $request->last_name ?? '',
                'email' => $request->login_email,
                'role_id' => $role_id,
                'is_active' => strtolower($request->employee_status) === 'active',
            ]);

            // Update password only if provided
            if ($request->filled('temporary_password')) {
                $user->update(['password' => bcrypt($request->temporary_password)]);
            }

            // Handle shift info
            $shiftTypeId = ShiftType::where('name', $request->shift_type)->value('sid');
            $shiftTimeId = CustomShift::where('start_time', $request->shift_in)
                ->where('end_time', $request->shift_out)
                ->where('shift_type_id', $shiftTypeId)
                ->value('csid');
            $modetype = WorkMode::where('name', $request->work_mode)->value('modeid');

            // Update Employee Profile
            $employee->update([
                'photo' => $photoPath ?? "",
                'personal_email' => $request->personal_email,
                'official_email' => $request->official_email,
                'designation' => $designation,
                'department_id' => $request->department,
                'shift' => $shiftTypeId,
                'shift_time_id' => $shiftTimeId,
                'custom_start_time' => $request->shift_in,
                'custom_end_time' => $request->shift_out,
                'emp_type' => $modetype,
                'joining_date' => $request->joining_date,
                'emp_status' => $request->employee_type,
                'confirmation_date' => $request->confirmation_date ?? '',
                'notice_period_start_date' => $request->notice_period_start_date ?? '',
                'notice_period_end_date' => $request->notice_period_end_date ?? '',
                'dob' => $request->date_of_birth,
                'gender' => $request->gender,
                'emp_id' => $request->employee_id,
                'blood_group' => $request->blood_group,
                'reporter' => $reporterIds,
                'office_location' => $request->office_location,
            ]);

            // Update Address
            $this->updateAddressSection($request, $user->id, $tenantId);

            // Update Documents if provided
            if ($request->hasFile('resume_cv')) {
                $this->updateDocument($request, $user->id, 'resume_cv');
            }
            if ($request->hasFile('id_proof')) {
                $this->updateDocument($request, $user->id, 'id_proof');
            }
            if ($request->hasFile('offer_letter')) {
                $this->updateDocument($request, $user->id, 'offer_letter');
            }



            // Update Leave Balance if needed
            $request->merge(['userId' => $user->id]);
            (new LeaveController)->balanceLeaves($request);

            // Update Manage Shift
            $shiftRequest = new Request([
                'user_id' => $user->id,
                'custom_shift_start' => $request->shift_in,
                'custom_shift_end' => $request->shift_out,
                'shiftType' => $shiftTypeId,
            ]);
            (new ProfileController)->updateManageShifts($shiftRequest);

            $session->commitTransaction();
            return $this->successResponse([], 'Employee updated successfully', 200);
        } catch (\Exception $e) {
            $session->abortTransaction();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update employee.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function getReporters()
    {
        $permission = Permission::where('slug', 'is_reporter')->first();
        if (!$permission) {
            return $this->successResponse([], 'No reporter permission found', 200);
        }
        $roleIds = Role::where('permissions', $permission->_id)->pluck('role_id')->toArray();

        $reporters = User::whereIn('role_id', $roleIds)
            ->where('is_active', true)->select('_id', 'first_name', 'last_name', 'email', 'is_active')->get();

        // $extraEmails = get_reporters_except_TL();
        // if (!empty($extraEmails)) {
        //     $query->orWhere(function ($q) use ($extraEmails) {
        //         $q->whereIn('email', $extraEmails)
        //           ->where('is_active', true);
        //     });
        // }

        // $reporters = $query->get();

        return $this->successResponse($reporters, 'Reporters retrieved successfully', 200);
    }


    public function getEmployeeList(Request $request)
    {
        try {
            $validated = $request->validate([
                'department_id' => 'nullable|string',
                'designation_id' => 'nullable|string',
                'status' => 'nullable|string|',
                'per_page' => 'nullable|integer|min:1|max:100',
                'page' => 'nullable|integer|min:1',
            ]);

            $tenantId = Auth::user()->tenant_id;
            $departmentId = $validated['department_id'] ?? null;
            $designationId = (int)($validated['designation_id'] ?? 0) ?: null;
            $statusFilter = $validated['status'] ?? null;
            $perPage = (int) ($validated['per_page'] ?? 10);
            $page = (int) ($validated['page'] ?? 1);
            $startDate = Carbon::today()->startOfDay();
            $endDate = Carbon::today()->endOfDay();
            $search = $request->search ?? '';
            $search = preg_replace('/\s+/', ' ', $search);
            $search = trim($search);
            $search_arr = explode(' ', $search);


            $users = User::where('tenant_id', $tenantId)
                ->whereHas('profile', function ($q) use ($departmentId, $designationId) {
                    if (!empty($departmentId) && $departmentId !== 'all') {
                        $q->where('department_id', $departmentId);
                    }
                    if (!empty($designationId) && $designationId !== 'all') {
                        $q->where('designation', $designationId);
                    }
                })->where(function ($query) use ($search, $search_arr) {
                    if (count($search_arr) === 2) {
                        $query->where(function ($q) use ($search_arr) {
                            $q->where('first_name', 'like', '%' . $search_arr[0] . '%')
                                ->where('last_name', 'like', '%' . $search_arr[1] . '%');
                        });
                    } else if (count($search_arr) === 1) {
                        $query->where(function ($q) use ($search_arr) {
                            $q->where('first_name', 'like', '%' . $search_arr[0] . '%')
                                ->orWhere('last_name', 'like', '%' . $search_arr[0] . '%');
                        });
                    }
                })->when($statusFilter, function ($q) use ($statusFilter, $startDate, $endDate) {   
               if ($statusFilter === 'Offline') {
                $q->where(function($query) use ($startDate, $endDate) {
                    $query->whereHas('workSummary', function ($q) use ($startDate, $endDate) {
                        $q->whereBetween('created_at', [$startDate, $endDate])
                            ->whereRaw(['working_status' => new \MongoDB\BSON\Regex('^offline$', 'i')]);
                    })
                    ->orWhereDoesntHave('workSummary', function ($q) use ($startDate, $endDate) {
                        $q->whereBetween('created_at', [$startDate, $endDate]);
                    });
                });
            } else {
                $q->whereHas('workSummary', function ($query) use ($statusFilter, $startDate, $endDate) {
                    $query->whereBetween('created_at', [$startDate, $endDate])
                        ->whereRaw(['working_status' => new \MongoDB\BSON\Regex('^' . preg_quote(strtolower($statusFilter), '/') . '$', 'i')]);
                });
            }
            }) ->with([
                    'profile.department' => fn($q) => $q->select('id', 'name'),
                    'profile.getDesignation' => fn($q) => $q->select('designation_id', 'name'),
                    'profile' => fn($q) => $q->select('user_id', 'photo', 'department_id', 'designation', 'reporter'),
                    'workSummary' => fn($q) => $q->whereBetween('created_at', [$startDate, $endDate])->select('user_id', 'working_status', 'working_hours')
                ])->orderBy('created_at', 'desc')
                ->paginate($perPage, ['id', 'first_name', 'last_name', 'email'], 'page', $page);

            $reporterIds = collect($users->items())->pluck('profile.reporter')->flatten()->unique()->filter()->toArray();
            $teamLeadsData = [];
            if (!empty($reporterIds)) {
                $teamLeadsData = User::whereIn('_id', $reporterIds)
                    ->with('profile.getDesignation:designation_id,name')
                    ->get()
                    ->keyBy('_id')
                    ->map(function ($rep) {
                        return [
                            'id'          => $rep->_id,
                            'name'        => $rep->first_name . ' ' . $rep->last_name,
                            'photo'       => $rep->profile->photo ?? '',
                            'designation' => $rep->profile->getDesignation->name ?? '',
                        ];
                    })->toArray();
            }

            $employees = collect($users->items())->map(function ($user) use ($teamLeadsData) {
                $profile = $user->profile;
                $summary = $user->workSummary->first();
                $status = $summary->working_status ?? 'Offline';
                $workingSec = $summary->working_hours ?? 0;
                $teamLeads = array_filter(array_map(fn($id) => $teamLeadsData[$id] ?? null, $profile->reporter ?? []));
                return [
                    'user_id'       => $user->_id,
                    'name'          => $user->first_name . ' ' . $user->last_name,
                    'designation'   => $profile->getDesignation->name ?? '',
                    'photo'         => $profile->photo ?? '',
                    'department'    => $profile->department->name ?? '',
                    'team_leader'   => array_values($teamLeads),
                    'status'        => $status,
                    'working_hours' => formatDuration($workingSec),
                ];
            })->toArray();

            return response()->json([
                'success' => true,
                'data' => $employees,
                'pagination' => [
                    'current_page'   => $users->currentPage(),
                    'per_page'       => $users->perPage(),
                    'total'          => $users->total(),
                    'last_page'      => $users->lastPage(),
                    'has_more_pages' => $users->hasMorePages(),
                    'next_page_url'  => $users->nextPageUrl(),
                    'prev_page_url'  => $users->previousPageUrl(),
                ]
            ]);
        } catch (QueryException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Database error occurred while fetching employee list',
            ], 500);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }




    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }



    public function userMonthlyInsights(Request $request)
    {
        try {
            $tenantId = Auth::user()->tenant_id;
            $userId = Auth::id();

            // Get month_year from request like "June 2025"
            $monthYear = $request->input('month_year');

            if ($monthYear) {
                try {
                    $date = Carbon::createFromFormat('F Y', $monthYear);
                    $selectedMonth = $date->month;
                    $selectedYear = $date->year;
                } catch (\Exception $e) {
                    return $this->errorResponse('Invalid month_year format. Use "June 2025"', 422);
                }
            } else {
                $selectedMonth = Carbon::now()->month;
                $selectedYear = Carbon::now()->year;
            }

            // Fetch tenant config and get grace period & weekly offs
            $tenantConfig = TenantConfig::where('tenant_id', $tenantId)->first();
            $config = $tenantConfig ? $tenantConfig->config : [];
            $gracePeriod = (int)($config['thresholds']['details']['grace_period'] ?? 0);
            $weeklyOffs = $config['weekly_offs'] ?? ['sat', 'sun'];

            // Dynamic leave types
            $leaveTypes = collect($config['leave_types'] ?? [])->pluck('name')->toArray();

            // Calculate total working days excluding weekly offs
            $period = CarbonPeriod::create(
                Carbon::create($selectedYear, $selectedMonth, 1),
                Carbon::create($selectedYear, $selectedMonth)->endOfMonth()
            );

            $totalWorkingDays = 0;
            foreach ($period as $date) {
                if (!in_array(strtolower($date->format('D')), $weeklyOffs)) {
                    $totalWorkingDays++;
                }
            }

            // Format date strings for MongoDB filtering
            $startDateStr = Carbon::create($selectedYear, $selectedMonth, 1)->format('Y-m-d');
            $endDateStr = Carbon::create($selectedYear, $selectedMonth)->endOfMonth()->format('Y-m-d');

            // Fetch user with related data
            $user = User::where('tenant_id', $tenantId)
                ->where('id', $userId)
                ->with([
                    'profile.getDesignation',
                    'profile.department',
                    'workSummary' => fn($q) => $q->whereMonth('date', $selectedMonth)->whereYear('date', $selectedYear),
                    'leaves' => fn($q) => $q->where('details.date', '>=', $startDateStr)
                        ->where('details.date', '<=', $endDateStr),
                    'attendances' => fn($q) => $q->whereBetween('date', [new \DateTime($startDateStr), new \DateTime($endDateStr)])
                        ->where('type', 'in')
                        ->where('shift', 'start'),
                ])
                ->first(['id', 'first_name', 'last_name', 'email']);

            if (!$user) {
                return $this->errorResponse('User not found', 404);
            }

            $workSummaries = $user->workSummary;
            $leaves = $user->leaves;

            // Calculate late days
            $daysLate = 0;
            $customStartTime = optional($user->profile)->custom_start_time;

            if ($customStartTime) {
                foreach ($user->attendances as $attendance) {
                    try {
                        $attendanceDate = Carbon::parse($attendance->date)->format('Y-m-d');
                        $shiftStart = Carbon::createFromFormat('Y-m-d h:i A', "{$attendanceDate} {$customStartTime}", config('app.timezone'));
                        $graceLimit = $shiftStart->copy()->addMinutes($gracePeriod);

                        $loginTime = Carbon::createFromTimestampUTC($attendance->time)->setTimezone(config('app.timezone'));

                        if ($loginTime->gt($graceLimit)) {
                            $daysLate++;
                        }
                    } catch (\Exception $e) {
                        // Ignore parse errors
                    }
                }
            } else {
                $daysLate = $workSummaries->where('is_late', true)->count();
            }

            // Leave counts
            $leaveTypeCounts = [];
            foreach ($leaveTypes as $type) {
                $leaveTypeCounts[$type] = 0;
            }

            foreach ($leaves as $leave) {
                if (!empty($leave->details) && is_array($leave->details)) {
                    foreach ($leave->details as $detail) {
                        $detailDate = Carbon::parse($detail['date']);
                        if ($detailDate->month == $selectedMonth && $detailDate->year == $selectedYear) {
                            $typeKey = $detail['type'] ?? null;
                            if ($typeKey && in_array($typeKey, $leaveTypes)) {
                                $leaveTypeCounts[$typeKey] += 1;
                            }
                        }
                    }
                }
            }

            // Response
            $insight = [
                'total_working_days' => $totalWorkingDays,
                'present_days' => $workSummaries->where('status', 'Present')->count(),
                'days_late' => $daysLate,
                ...collect($leaveTypeCounts)->mapWithKeys(fn($val, $key) => [strtolower($key) . '_leave' => $val])->toArray(),
                'leave_without_pay' => $leaveTypeCounts['LWP'] ?? 0,
            ];

            return $this->successResponse($insight, 'Success');
        } catch (\Exception $e) {
            Log::error("Error in userMonthlyInsights: " . $e->getMessage());
            return $this->errorResponse('An unexpected error occurred', 500);
        }
    }
}
