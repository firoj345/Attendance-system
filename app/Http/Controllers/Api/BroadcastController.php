<?php

namespace App\Http\Controllers\Api;

use DateTime;
use Carbon\Carbon;
use App\Models\Role;
use App\Models\User;
use App\Models\BroadCast;
use Illuminate\Http\Request;
use App\Jobs\BroadcastSendJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Notification;


class BroadcastController extends Controller
{
    /**
     * Display a listing of the resource.
     */

    public function index(Request $request)
    {
        try {
            $authUser   = $request->user();
            $tenantId   = $authUser->tenant_id;
            $userRoleId = (string) $authUser->role_id;
            $hasAllPerm = $authUser->hasAllPermissions();

            // ---- get role name of logged in user
            $roleName = Role::where('tenant_id', $tenantId)
                ->where('role_id', $authUser->role_id)
                ->value('name');
            $roleName = $roleName ? strtolower($roleName) : null;

            Log::debug('Broadcast Index User Info', [
                'user_id'    => $authUser->id,
                'user_role_id' => $userRoleId,
                'user_role_name' => $roleName,
                'has_all_permissions' => $hasAllPerm,
            ]);

            $perPage = (int) $request->input('per_page', 10);

            // ---- 1. Base query: tenant broadcasts
            $messagesQuery = BroadCast::query()
                ->select(['_id', 'title', 'body', 'audience', 'roles', 'status', 'created_at', 'tenant_id', 'user_id'])
                ->with('user.profile:_id,first_name,last_name,photo')
                ->where('tenant_id', $tenantId);

            // ---- 2. Search filter
            if ($search = trim($request->search ?? '')) {
                $search = preg_replace('/\s\s+/', ' ', $search);

                $messagesQuery->where(function ($query) use ($search) {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('body', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($q) use ($search) {
                            $q->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");
                        });
                });
            }

            // ---- 3. Role-based filtering
            $messagesQuery->where(function ($q) use ($userRoleId, $roleName, $hasAllPerm) {
                // Everyone sees broadcasts sent to all
                $q->where('audience', 'all');

                if ($hasAllPerm) {
                    // user with all permissions sees all role broadcasts
                    $q->orWhere('audience', 'role');
                } else {
                    // Otherwise only broadcasts that contain their roleId or roleName
                    $q->orWhere(function ($sub) use ($userRoleId, $roleName) {
                        $sub->where('audience', 'role')
                            ->where(function ($roleQ) use ($userRoleId, $roleName) {
                                $roleConditions = array_filter([
                                    (string) $userRoleId,
                                    strtolower((string) $userRoleId),
                                    $roleName ? strtolower($roleName) : null,
                                    $roleName ? ucfirst($roleName) : null,
                                ]);

                                $roleQ->whereIn('roles', $roleConditions);
                            });
                    });
                }
            });

            // ---- 4. Paginate
            $paginated = $messagesQuery->latest()->paginate($perPage);

            Log::debug('Broadcast Query Result Count', [
                'count' => $paginated->total()
            ]);

            // ---- 5. Shape response
            $data = $paginated->getCollection()->map(function ($msg) {
                return [
                    'id'         => (string) $msg->_id,
                    'title'      => $msg->title,
                    'audience'   => $msg->audience,
                    'status'     => $msg->status ?? 'N/A',
                    'roles'      => $msg->roles,
                    'created_at' => \Carbon\Carbon::parse($msg->created_at)->format('M d, Y h:i A'),
                    'user'       => [
                        'first_name' => $msg->user->first_name ?? '',
                        'last_name'  => $msg->user->last_name ?? '',
                        'photo'      => $msg->user->profile->photo ?? '',
                    ]
                ];
            });

            // ---- 6. Return
            return $this->successResponse([
                'data' => $data,
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'per_page'     => $paginated->perPage(),
                    'total'        => $paginated->total(),
                    'last_page'    => $paginated->lastPage(),
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error('Error fetching broadcasts: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return $this->errorResponse('Failed to fetch broadcasts', 500);
        }
    }




    /**
     * Show the form for creating a new resource.
     */
    public function create() {}

    /**
     * Store a newly created resource in storage.
     */

    public function store(Request $request)
    {
        $user = $request->user();

        // ----- 1. Permission Check
        if (!$user->hasPermission('create_broadcast')) {
            return $this->errorResponse("Broadcast Send Failed: You do not have permission to create broadcast", 403);
        }

        // ----- 2. Validation
        $rules = [
            'title'      => 'required|max:90|regex:/^[a-zA-Z0-9\.,\-@&:()\/ ]+$/',
            'body'       => 'required|max:2500000',
            'audience'   => 'required|in:all,role',
            'roles'      => 'required_if:audience,role|array',
            'channels'   => 'required|array',
            'channels.*' => 'in:in_app,email,slack',
            'schedule_type'   => 'required|in:now,later',
            'scheduled_date'  => 'required_if:schedule_type,later|date',
            'scheduled_time'  => 'required_if:schedule_type,later|date_format:H:i',
        ];

        $messages = [
            'roles.required_if' => 'Please select at least one role when audience is set to "role".',
            'body.max'          => 'Max size of body with image is 2500000 characters long with html tags!!',
            'scheduled_time.required_if' => 'Scheduled time is required when scheduling for later.'
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return $this->errorResponse("Validation failed", 422, $validator->errors());
        }

        // ----- 3. Normalize schedules
        $schedules = $request->input('schedules', []);
        if (is_string($schedules)) {
            $schedules = json_decode($schedules, true) ?? [];
        }

        // ----- 4. Create Broadcast
        $broadcast = Broadcast::create([
            'user_id'   => $user->id,
            'title'     => $request->title,
            'body'      => $request->body,
            'tenant_id' => $user->tenant_id,
            'seen_by'   => [],
            'audience'  => $request->audience,
            'roles'     => $request->roles ?? [],
            'channels'  => $request->channels ?? [],
            'status'    => Broadcast::STATUS_DRAFT // default; will update below
        ]);

        // ----- 5. Handle Schedule
        $scheduleType = $request->schedule_type;

        if ($scheduleType === 'later') {
            // Build datetime from date + time
            $scheduledAt = Carbon::parse(
                $request->scheduled_date . ' ' . $request->scheduled_time
            );

            if ($scheduledAt->isFuture()) {
                BroadcastSendJob::dispatch($broadcast, $user->id)->delay($scheduledAt);
                $broadcast->status = BroadCast::STATUS_SCHEDULED;
                $broadcast->scheduled_at = $request->scheduled_date . ' ' . $request->scheduled_time;
                $broadcast->save();
                return $this->successResponse($broadcast, "Broadcast scheduled successfully");
            } else {
                $broadcast->status = BroadCast::STATUS_FAILED;
                $broadcast->save();
                return $this->errorResponse("Scheduled time must be in the future", 422);
            }
        }

        // ----- 6. Send Immediately
        if ($scheduleType === 'now') {
            try {
                BroadcastSendJob::dispatch($broadcast, $user->id);
                $broadcast->status = BroadCast::STATUS_SENT; // will become "sent" in job
                $broadcast->save();

                return $this->successResponse($broadcast, "Broadcast queued for sending");
            } catch (\Exception $e) {
                Log::error("Broadcast send failed: " . $e->getMessage());
                $broadcast->status = BroadCast::STATUS_FAILED;
                $broadcast->save();

                return $this->errorResponse("Broadcast Send Failed: " . $e->getMessage(), 500);
            }
        }

        // Fallback
        return $this->successResponse($broadcast, "Broadcast saved as draft");
    }

    protected function sendBroadcastNow(BroadCast $broadcast, $user)
    {
        try {

            if ($broadcast->audience === 'all') {
                $users = User::where('tenant_id', $user->tenant_id)->get();
            } else {
                $resolvedRoleIds = Role::where('tenant_id', $user->tenant_id)
                    ->whereIn('role_id', $broadcast->roles)
                    ->pluck('role_id')->toArray();
                $users = User::where('tenant_id', $user->tenant_id)
                    ->whereIn('role_id', $resolvedRoleIds)
                    ->get();
            }

            $notify_type = "Broadcast";
            $notify_type_details_id = $broadcast->_id;

            $info = [
                "first_name" => $user->first_name,
                "last_name"  => $user->last_name,
                "photo"      => $user->profile->photo ?? '',
                "info"       => $broadcast->title,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id
            ];

            // In-App
            if (in_array("in_app", $broadcast->channels)) {
                broadcast(new \App\Events\RealTimeMessage(
                    $broadcast->title,
                    $broadcast->body,
                    now()->format("F d, Y h:i:s A"),
                    $user->first_name,
                    $user->last_name
                ))->toOthers();

                Notification::send($users, new Notifications($info));

                broadcast(new \App\Events\RealTimeMessageNotification(
                    "noti",
                    $notify_type,
                    $notify_type_details_id,
                    now()
                ))->toOthers();
            }

            // Email
            if (in_array("email", $broadcast->channels)) {
                foreach ($users as $u) {
                    if (!empty($u->email)) {
                        Mail::to($u->email)->queue(
                            new \App\Mail\BroadcastMail($broadcast->title, $broadcast->body, $user)
                        );
                    }
                }
            }

            // Slack
            if (in_array("slack", $broadcast->channels)) {
                Notification::send(
                    $users,
                    new \App\Notifications\SlackNotification(
                        label: "Broadcast",
                        attendance: null,
                        user: $user,
                        message: $broadcast->title,
                        notificationType: 'broadcast'
                    )
                );
            }

            // Mark status sent
            $broadcast->update(['status' => true]);
        } catch (\Throwable $e) {
            Log::error("Broadcast Sending Error: " . $e->getMessage());
        }
    }
    /**
     * Display the specified resource.
     */
    public function show(string $id, Request $request)
    {
        $authUser = $request->user();
        $tenantId = $authUser->tenant_id;

        // ---- 1. Fetch broadcast
        $broadcast = BroadCast::with('user.profile')
            ->where('_id', $id)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$broadcast) {
            return response()->json([
                'success' => false,
                'message' => 'Broadcast not found'
            ], 404);
        }

        // ---- 2. Check audience rules
        if ($broadcast->audience === 'role') {
            // Always normalize roles to array
            $broadcastRoles = $broadcast->roles;
            if (!is_array($broadcastRoles)) {
                $broadcastRoles = [$broadcastRoles];
            }

            // Normalize broadcast roles to lowercase strings
            $broadcastRoles = array_map(fn($r) => strtolower((string) $r), $broadcastRoles);

            $userRoleId = (string) $authUser->role_id;
            Log::info('Broadcast role check', [
                'user_role_id'    => $userRoleId,
                'broadcast_roles' => $broadcastRoles
            ]);

            // ---- Fetch all roles for this tenant
            $tenantRoles = Role::where('tenant_id', $tenantId)->get(['role_id', 'name']);

            $resolvedRoleIds = $tenantRoles->filter(function ($role) use ($broadcastRoles) {
                // match either by exact id or case-insensitive name
                return in_array(strtolower((string) $role->role_id), $broadcastRoles, true) ||
                    in_array(strtolower($role->name ?? ''), $broadcastRoles, true);
            })->pluck('role_id')->map(fn($id) => (string) $id)->toArray();

            Log::info('Resolved allowed role_ids', ['resolved_role_ids' => $resolvedRoleIds]);

            if (!in_array($userRoleId, $resolvedRoleIds, true)) {
                Log::warning('Access denied for broadcast', [
                    'user_role_id' => $userRoleId,
                    'resolved_ids' => $resolvedRoleIds
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to view this broadcast'
                ], 403);
            }
        }

        // ---- 3. Build response
        $data = [
            'id'         => $broadcast->_id,
            'title'      => $broadcast->title,
            'body'       => $broadcast->body,
            'status'     => $broadcast->status,
            'audience'   => $broadcast->audience,
            'roles'      => $broadcast->roles,
            'created_at' => $broadcast->created_at?->diffForHumans(),
            'user_name'  => optional($broadcast->user)->first_name . ' ' . optional($broadcast->user)->last_name,
            'user_photo' => optional(optional($broadcast->user)->profile)->photo,
        ];

        return $this->successResponse([
            'data'    => $data,
            'success' => true
        ]);
    }
    /**
     * Show the form for editing the specified resource.
     */
    /**
     * Show form / data for editing
     */
    public function edit(string $id, Request $request)
    {
        $authUser = $request->user();
        $tenantId = $authUser->tenant_id;

        $broadcast = BroadCast::where('_id', $id)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$broadcast) {
            return response()->json([
                'success' => false,
                'message' => 'Broadcast not found'
            ], 404);
        }

        // Return all fields needed to pre-fill the edit UI
        return $this->successResponse([
            'success' => true,
            'data' => [
                'id'       => $broadcast->_id,
                'title'    => $broadcast->title,
                'body'     => $broadcast->body,
                'audience' => $broadcast->audience,
                'roles'    => $broadcast->roles,
                'channels' => $broadcast->channels,
                'schedules' => $broadcast->schedules,
                'status'   => $broadcast->status
            ]
        ]);
    }


    /**
     * Actually apply the edits and push updated notifications
     */
    public function update(string $id, Request $request)
    {
        $user = $request->user();

        if (!$user->hasPermission('create_broadcast')) {
            return $this->errorResponse([
                'data' => "Update Failed: You do not have permission to update broadcast",
                'success' => false
            ], 403);
        }

        $request->validate([
            'title'      => 'required|max:90|regex:/^[a-zA-Z0-9\.,\-@&:()\/ ]+$/',
            'body'       => 'required|max:2500000',
            'audience'   => 'required|in:all,role',
            'roles'      => 'required_if:audience,role|array',
            'channels'   => 'required|array',
            'channels.*' => 'in:in_app,email,slack',
        ]);

        $schedules = $request->schedules ?? [];
        if (is_string($schedules)) {
            $schedules = json_decode($schedules, true) ?? [];
        }

        // ---- locate broadcast
        $broadcast = BroadCast::where('_id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$broadcast) {
            return $this->errorResponse([
                'data' => "Broadcast not found",
                'success' => false
            ], 404);
        }

        // ---- update fields
        $broadcast->update([
            'title'     => $request->title,
            'body'      => $request->body,
            'audience'  => $request->audience,
            'roles'     => $request->roles ?? [],
            'channels'  => $request->channels ?? [],
            'schedules' => $schedules,
            'status'    => false
        ]);

        try {
            // Resolve recipients (identical to store)
            if ($request->audience === 'all') {
                $users = User::where('tenant_id', $user->tenant_id)->get();
            } else {
                $rawRoles = $request->roles ?? [];
                $resolvedRoleIds = Role::where('tenant_id', $user->tenant_id)
                    ->where(function ($q) use ($rawRoles) {
                        $q->whereIn('role_id', $rawRoles)
                            ->orWhereIn('name', $rawRoles);
                    })
                    ->pluck('role_id')
                    ->toArray();

                $users = User::where('tenant_id', $user->tenant_id)
                    ->whereIn('role_id', $resolvedRoleIds)
                    ->get();
            }

            $notify_type = "Broadcast Updated";
            $notify_type_details_id = $broadcast->_id;

            $info = [
                "first_name" => $user->first_name,
                "last_name"  => $user->last_name,
                "photo"      => $user->profile->photo ?? '',
                "info"       => $request->title,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id
            ];

            // In-App
            if (in_array("in_app", $request->channels)) {
                broadcast(new \App\Events\RealTimeMessage(
                    $request->title,
                    $request->body,
                    now()->format("F d, Y h:i:s A"),
                    $user->first_name,
                    $user->last_name
                ))->toOthers();

                Notification::send($users, new Notifications($info));

                broadcast(new \App\Events\RealTimeMessageNotification(
                    "noti",
                    $notify_type,
                    $notify_type_details_id,
                    now()
                ))->toOthers();
            }

            // Email
            if (in_array("email", $request->channels)) {
                foreach ($users as $u) {
                    if (!empty($u->email)) {
                        Mail::to($u->email)->queue(
                            new \App\Mail\BroadcastMail($request->title, $request->body, $user)
                        );
                    }
                }
            }

            // Slack
            if (in_array("slack", $request->channels)) {
                Notification::send(
                    $users,
                    new \App\Notifications\SlackNotification(
                        label: "Broadcast Updated",
                        attendance: null,
                        user: $user,
                        message: $request->title,
                        notificationType: 'broadcast'
                    )
                );
            }
        } catch (\Throwable $e) {
            Log::error("Broadcast Update Error: " . $e->getMessage());
        }

        return $this->successResponse([
            'data' => 'Broadcast Updated & Sent Successfully',
            'success' => true
        ]);
    }


    public function destroy(string $id, Request $request)
    {
        $user = $request->user();

        // ---- 1. Permission Check
        if (!$user->hasPermission('create_broadcast')) {
            return $this->errorResponse([
                'data' => "Broadcast Delete Failed: You do not have permission to delete broadcast",
                'success' => false
            ], 403);
        }

        // ---- 2. Locate broadcast in this tenant only
        $broadcast = BroadCast::where('_id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$broadcast) {
            return $this->errorResponse([
                'data' => "Broadcast not found",
                'success' => false
            ], 404);
        }

        // ---- 3. Delete
        try {
            $broadcast->delete();

            return $this->successResponse([
                'data'    => "Broadcast Deleted Successfully",
                'success' => true
            ]);
        } catch (\Throwable $e) {
            Log::error("Broadcast Delete Error: " . $e->getMessage());
            return $this->errorResponse([
                'data'    => "Unable to delete broadcast",
                'success' => false
            ], 500);
        }
    }
}
