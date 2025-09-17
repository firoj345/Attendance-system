<?php

use App\Models\Employee;
use App\Models\ProjectManager;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Support\Facades\Log;


if (!function_exists('get_reporters_except_TL')) {
    function get_reporters_except_TL()
    {
        $extra_reporter_except_tl = ['supriya@klizos.com', 'joey@klizos.com', 'smondal@klizos.com', 'sayan.chanda@klizos.com'];
        return $extra_reporter_except_tl;
    }
}

if (!function_exists('getUserIdsByReporter')) {
    function getUserIdsByReporter($reporter)
    {
        if (isset($reporter) && $reporter != "") {
            $memberIds = Employee::where("reporter", $reporter)->pluck('user_id')->toArray();
            $projectIds = ProjectManager::where('user_id', $reporter)->pluck('project_id')->toArray();
            if (isset($projectIds) && count($projectIds) > 0) {
                $projectUserIds = ProjectMember::whereIn('project_id', $projectIds)->pluck('user_id')->toArray();
            }
            if (isset($projectUserIds) && count($projectUserIds) > 0) {
                $userIds = array_merge($memberIds, $projectUserIds);
                $userIds = array_unique($userIds);
            } else {
                $userIds = $memberIds;
            }
            return $userIds;
        } else {
            return [];
        }
    }
}

if (!function_exists('getReporterIds')) {
    
    function getReporterIds($user)
    {
        if (!is_object($user)) {
            $user = User::where('_id', $user)->first();
            if (!$user) {
                return [];
            }
        }
        $projectIds = [];
        $projectMembers = ProjectMember::where('user_id', $user->_id)->get()->unique('project_id');
        if ($projectMembers->isNotEmpty()) {
            foreach ($projectMembers as $member) {
                array_push($projectIds, $member['project_id']);
            }
            if (!empty($projectIds)) {
                $projectManagers =ProjectManager::whereIn('project_id', $projectIds)->get()->unique('user_id');
            }
            $managerIds = [];
            if (isset($projectManagers) && $projectManagers->isNotEmpty()) {
                foreach ($projectManagers as $manager) {
                    array_push($managerIds, $manager['user_id']);
                }
            }
            $profileReporters = isset($user->profile->reporter) ? $user->profile->reporter : [];
            if (!is_array($profileReporters)) {
                $profileReporters = json_decode($profileReporters, true) ?: [];
            }
            if (count($managerIds) > 0) {
                $reporters = User::whereIn("_id", $profileReporters)
                    ->orWhereIn("_id", $managerIds)
                    ->get()
                    ->unique('_id');
            } else {
                $reporters =User::whereIn("_id", $profileReporters)
                    ->get()
                    ->unique('_id');
            }
        } else {
            $profileReporters = isset($user->profile->reporter) ? $user->profile->reporter : [];
            if (!is_array($profileReporters)) {
                $profileReporters = json_decode($profileReporters, true) ?: [];
            }
            $reporters = User::whereIn("_id", $profileReporters)
                ->get()
                ->unique('_id');
        }
        $reporterIds = [];
        foreach ($reporters as $reporter) {
            array_push($reporterIds, $reporter->_id);
        }
        return $reporterIds ?? [];
    }
}



if (!function_exists('getReporterIdsByUserId')) {
    function getReporterIdsByUserId($user_id)
    {
        $projectIds = [];
        $user = User::with('profile')->where('_id', $user_id)->first();
        $projectMembers = ProjectMember::where('user_id', $user_id)->get()->unique('project_id');
        if ($projectMembers->isNotEmpty()) {
            foreach ($projectMembers as $member) {
                array_push($projectIds, $member['project_id']);
            }
            if (!empty($projectIds)) {
                $projectManagers = ProjectManager::whereIn('project_id', $projectIds)->get()->unique('user_id');
            }
            $managerIds = [];
            if (isset($projectManagers) && $projectManagers->isNotEmpty()) {
                foreach ($projectManagers as $manager) {
                    array_push($managerIds, $manager['user_id']);
                }
            }
            $reporterIds = [];
            if (isset($user->profile) && isset($user->profile->reporter)) {
                $reporters = User::whereIn("_id", $user->profile->reporter)
                    ->orWhereIn("_id", $managerIds)
                    ->get()
                    ->unique('_id');
            } else {
                $reporters = User::whereIn("_id", $managerIds)->get()->unique('_id');
            }
            foreach ($reporters as $reporter) {
                array_push($reporterIds, $reporter->_id);
            }
        } else {
            $reporterIds = [];
            if (isset($user->profile) && isset($user->profile->reporter)) {
                $reporters = User::whereIn("_id", $user->profile->reporter)->get()->unique('_id');
                foreach ($reporters as $reporter) {
                    array_push($reporterIds, $reporter->_id);
                }
            }
        }
        return $reporterIds ?? [];
    }
}




if (!function_exists('getReceiverEmailList')) {
    function getReceiverEmailList($user)
    {
        $receiver_email_list = [];
        $reporterIds = getReporterIds($user);
        $reporters  = User::whereIn("_id", $reporterIds)->get();
        if (isset($reporters) && count($reporters) > 0) {
            foreach ($reporters as $user) {
                array_push($receiver_email_list, $user->email);
            }
        }

        return $receiver_email_list;
    }
}


function formatDuration($seconds)
{
    if ($seconds <= 0) return '0h 0m';

    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);

    return "{$hours}h {$minutes}m";
}

function pagination($paginator)
{
    return [
        'data' => $paginator->items(),
        'pagination' => [
            'current_page'    => $paginator->currentPage(),
            'per_page'        => $paginator->perPage(),
            'total'           => $paginator->total(),
            'last_page'       => $paginator->lastPage(),
            'from'            => $paginator->firstItem(),
            'to'              => $paginator->lastItem(),
            'has_more_pages'  => $paginator->hasMorePages(),
        ]
    ];
}
