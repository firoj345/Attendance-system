<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $groups = [
            'User Management' => [
                ['name' => 'View Users', 'slug' => 'view_users'],
                ['name' => 'Show User', 'slug' => 'show_user'],
                ['name' => 'Create Users', 'slug' => 'create_users'],
                ['name' => 'Edit Users', 'slug' => 'edit_users'],
                ['name' => 'Delete Users', 'slug' => 'delete_users'],
            ],
            'Attendance Management' => [
                [
                    'name' => 'Attendance View',
                    'slug' => 'attendance_view',
                    'children' => [
                        ['name' => 'View Own Attendance', 'slug' => 'view_own_attendance'],
                        ['name' => 'View Others Attendance', 'slug' => 'view_others_attendance'],
                    ],
                ],
                [
                    'name' => 'Attendance List',
                    'slug' => 'view_attendance_list',
                    'children' => [
                        ['name' => 'View Own Attendance Reports', 'slug' => 'view_own_attendance_reports'],
                        ['name' => 'View Others Attendance Reports', 'slug' => 'view_others_attendance_reports'],
                    ],
                ],
            ],
            'Role Management' => [
                ['name' => 'Role Summary', 'slug' => 'role_summary'],
                ['name' => 'Create Roles', 'slug' => 'create_roles'],
                ['name' => 'Edit Roles', 'slug' => 'edit_roles'],
                ['name' => 'View Roles', 'slug' => 'view_roles'],
                ['name' => 'Delete Roles', 'slug' => 'delete_roles'],
                ['name' => 'Get Roles', 'slug' => 'get_roles'],
                ['name' => 'Role Users', 'slug' => 'role_users'],
                ['name' => 'Role Permissions', 'slug' => 'roles_permission']
            ],
            'Leave Management' => [
                [
                    'name' => 'Leave View',
                    'slug' => 'leave_view',
                    'children' => [
                        ['name' => 'View Own Leaves', 'slug' => 'view_own_leaves'],
                        ['name' => 'View All Leaves', 'slug' => 'view_leave_requests'],
                    ],
                ],
                ['name' => 'Apply Leaves', 'slug' => 'apply_leaves'],
                [
                    'name' => 'Leave Edit',
                    'slug' => 'leave_edit',
                    'children' => [
                        ['name' => 'Edit Own Leaves', 'slug' => 'edit_own_leaves'],
                        ['name' => 'Edit Others Leaves', 'slug' => 'edit_others_leaves'],
                    ],
                ],
                ['name' => 'Cancel Leaves', 'slug' => 'cancel_leaves'],
                [
                    'name' => 'Leave Approval',
                    'slug' => 'leave_approval',
                    'children' => [
                        [
                            'name' => 'Level 1 Approval',
                            'slug' => 'level_1_approval',
                            'permissions' => [
                                ['name' => 'Approve Leaves', 'slug' => 'approve_leaves'],
                                ['name' => 'Reject Leaves', 'slug' => 'reject_leaves'],
                            ],
                        ],
                        [
                            'name' => 'Level 2 Approval',
                            'slug' => 'level_2_approval',
                            'permissions' => [
                                ['name' => 'Final Approve Leaves', 'slug' => 'final_approve_leaves'],
                                ['name' => 'Final Reject Leaves', 'slug' => 'final_reject_leaves'],
                            ],
                        ],
                    ],
                ],
                ['name' => 'Leave Request Notify', 'slug' => 'leave_request_notify'],
                ['name' => 'Reject Leaves', 'slug' => 'reject_leaves'],
                ['name' => 'View Leave Summray', 'slug' => 'view_leave_summary']
            ],
            'Reporter Management' => [
                [
                    'name' => 'Is Reporter',
                    'slug' => 'is_reporter',
                ],
            ],
            'Broadcast Management' => [
                'name'=>'Create Broadcast',
                'slug' => 'create_broadcast'
            ],


            'Early Leave Management' => [
                [
                    'name' => 'View Early Leave Requests',
                    'slug' => 'view_early_leave_requests',
                ],
                ['name' => 'Apply Early Leaves', 'slug' => 'apply_early_leaves'],
                [
                    'name' => 'Early Leave Edit',
                    'slug' => 'early_leave_edit',
                ],
                ['name' => 'Cancel Early Leaves', 'slug' => 'cancel_early_leaves'],
                [
                    'name' => 'Early Leave Approval',
                    'slug' => 'early_leave_approval',
                    'children' => [
                        [
                            'name' => 'Level 1 Approval',
                            'slug' => 'early_level_1_approval',
                            'permissions' => [
                                ['name' => 'Approve Early Leaves', 'slug' => 'approve_early_leaves'],
                                ['name' => 'Reject Early Leaves', 'slug' => 'reject_early_leaves'],
                            ],
                        ],
                        [
                            'name' => 'Level 2 Approval',
                            'slug' => 'early_level_2_approval',
                            'permissions' => [
                                ['name' => 'Final Approve Early Leaves', 'slug' => 'final_approve_early_leaves'],
                                ['name' => 'Final Reject Early Leaves', 'slug' => 'final_reject_early_leaves'],
                            ],
                        ],
                    ],
                ],
                ['name' => 'View Early Leave Summary', 'slug' => 'view_early_leave_summary']
            ],
            'Shift Management' => [
                [
                    'name' => 'View Shift Change Requests',
                    'slug' => 'view_shift_change_requests',
                    'children' => [
                        ['name' => 'View Others Shifts', 'slug' => 'view_others_shifts'],
                    ],
                ],
                ['name' => 'Apply Shifts', 'slug' => 'apply_shifts'],
                ['name' => 'Edit Shifts', 'slug' => 'edit_shifts'],
                ['name' => 'Shift Change Notify', 'slug' => 'shift_change_notify'],
                [
                    'name' => 'Shift Approval',
                    'slug' => 'shift_approval',
                    'children' => [
                        [
                            'name' => 'Shift Level 1 Approval',
                            'slug' => 'shift_level_1_approval',
                            'permissions' => [
                                ['name' => 'Approve Shifts', 'slug' => 'approve_shifts'],
                                ['name' => 'Reject Shifts', 'slug' => 'reject_shifts'],
                            ],
                        ],
                        [
                            'name' => 'Shift Level 2 Approval',
                            'slug' => 'shift_level_2_approval',
                            'permissions' => [
                                ['name' => 'Final Approve Shifts', 'slug' => 'final_approve_shifts'],
                                ['name' => 'Final Reject Shifts', 'slug' => 'final_reject_shifts'],
                            ],
                        ],
                    ],
                ],
            ],
            'Productivity Management' => [
                ['name' => 'View Productivity', 'slug' => 'view_productivity'],
            ],
            'Increment Management' => [
                ['name' => 'View Increments', 'slug' => 'view_increments'],
                ['name' => 'Create Increments', 'slug' => 'create_increments'],
                ['name' => 'Edit Increments', 'slug' => 'edit_increments'],
                ['name' => 'Delete Increments', 'slug' => 'delete_increments'],
            ],
            'Project Management' => [
                [
                    'name' => 'Project View',
                    'slug' => 'project_view',
                    'children' => [
                        ['name' => 'View Own Projects', 'slug' => 'view_own_projects'],
                        ['name' => 'View All Projects', 'slug' => 'view_all_projects'],
                    ],
                ],
                ['name' => 'Create Projects', 'slug' => 'create_projects'],
                ['name' => 'Edit Projects', 'slug' => 'edit_projects'],
                ['name' => 'Delete Projects', 'slug' => 'delete_projects'],
            ],
            'Task Management' => [
                ['name' => 'View Tasks', 'slug' => 'view_tasks'],
                ['name' => 'Create Tasks', 'slug' => 'create_tasks'],
                ['name' => 'Edit Tasks', 'slug' => 'edit_tasks'],
                ['name' => 'Delete Tasks', 'slug' => 'delete_tasks'],
            ],
            [
                'Holiday Management' => [
                    ['name' => 'View Holidays', 'slug' => 'view_holidays'],
                    ['name' => 'Create Holidays', 'slug' => 'create_holidays'],
                    ['name' => 'Edit Holidays', 'slug' => 'edit_holidays'],
                    ['name' => 'Delete Holidays', 'slug' => 'delete_holidays'],
                ],
            ],
            'Notification Management' => [
                ['name' => 'View Notifications', 'slug' => 'view_notifications'],
            ],
            [
                'name' => 'Daily Updates',
                'slug' => 'daily_updates',
                'children' => [
                    ['name' => 'View Daily Updates', 'slug' => 'view_daily_updates'],
                    ['name' => 'Send Daily Updates', 'slug' => 'send_daily_updates'],
                    ['name' => 'Edit Daily Updates', 'slug' => 'edit_daily_updates'],
                    ['name' => 'Delete Daily Updates', 'slug' => 'delete_daily_updates'],
                ],
            ],
        ];


        $insertPermission = function ($item, $group) use (&$insertPermission) {
            // Insert the root permission itself
            Permission::updateOrCreate(['slug' => $item['slug']], [
                'name' => $item['name'],
                'group' => $group,
            ]);

            if (isset($item['children'])) {
                foreach ($item['children'] as $child) {
                    $insertPermission($child, $group);
                }
            }

            if (isset($item['permissions'])) {
                foreach ($item['permissions'] as $perm) {
                    $insertPermission($perm, $group);
                }
            }
        };

        foreach ($groups as $group => $perms) {
            foreach ($perms as $perm) {
                $insertPermission($perm, $group);
            }
        }
    }
}
