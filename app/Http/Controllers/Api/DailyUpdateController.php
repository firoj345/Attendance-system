<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\User;
use App\Models\TaskStatus;
use App\Models\DailyUpdate;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Notifications\Notifications;
use Illuminate\Support\Facades\Mail;
use App\Services\RolePermissionService;
use Illuminate\Support\Facades\Notification;

class DailyUpdateController extends Controller
{
   
    public function index()
    {
        //
    }

 
    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user->hasPermission('submit_daily_updates')) {
            return $this->errorResponse('You do not have permission to submit daily updates.', 403);
        }

        $request->validate([
                'work_summary' => 'required|max:2500000',
                'date' => 'required',
            ]);

         $existingUpdate = DailyUpdate::where('user_id', $request->user()->id)
            ->where('date',  $request->date)
            ->first();
        if ($existingUpdate) {
            return $this->errorResponse('Daily update already submitted. Please edit the existing entry.', 422);
        }

          $uploadedFiles = [];
        if ($request->hasFile('updateFiles')) {
            foreach ($request->file('updateFiles') as $file) {
                $uploadedFiles[] = '/storage/' . $file->storeAs(
                    'DailyUpdates',
                    uniqid() . '.' . $file->getClientOriginalExtension(),
                    'public'
                );
            }
        }

        $dailyUpdate = DailyUpdate::create([
            'user_id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'work_summary' => $request->work_summary,
            'task_links' => json_decode($request->task_links ?? []),
            'date' =>  $request->date,
            'value' => $request->value ?? 0,
            'selected' => $request->selected,
            'needed' => $request->needed,
            'files' => $uploadedFiles,
            'modified_status' => 0,
        ]);
 
           $tenantconfigs = TenantConfig::where('tenant_id', $request->user()->tenant_id)->first();
            $email_notification_status = $tenantconfigs->email_notification_status??'No';
            $receiver_email = $tenantconfigs->daily_update_mail??'';
            $sender_email = $user->email??'';
            
        if($dailyUpdate){
            $notify_type = "Daily Update";
            $notify_type_details_id = $dailyUpdate->_id;
            $info = [
                "first_name" => $request->user()->first_name,
                "last_name" => $request->user()->last_name,
                "photo" => $request->user()->profile->photo ?? '',
                "info" => $dailyUpdate->work_summary,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id,
                'tenant_id' => $user->tenant_id
            ];

            try{
                $reporterIds = getReporterIds($user);
                $reporterUsers  = User::WhereIn("_id",$reporterIds)->get();
                $superiorUsers = User::admins()->get();
                $users = $reporterUsers->merge($superiorUsers);
        
                if( $sender_email !='' && $receiver_email!='' && $email_notification_status == 'Yes'){
                    // $this->sendDailyUpdateNotificationMail($notify_type,$info,$sender_email,$receiver_email,$dailyUpdate);
                }
                Notification::send($users, new Notifications($info));
                // broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
            }catch(\Throwable  $e){
            }
            return $this->successResponse([],"Update Sent Successfully", 200);
        }else{
            return $this->errorResponse("Update Sent Failed", 500);
        }
    }


    public function show(string $id)
        {
            $dailyUpdate = DailyUpdate::where("_id",$id)->with('user:_id,first_name,last_name,email','user.profile:user_id,photo','comments','comments.user:user_id,first_name,last_name','comments.user.profile:user_id,photo')->first();

            return $this->successResponse($dailyUpdate, 'Daily Update Details', 200);
        }


        public function update(Request $request, $id)
        {
            $user = $request->user();

            if (!$user->hasPermission('edit_daily_updates')) {
                return $this->errorResponse('You do not have permission to update daily updates.', 403);
            }

            $request->validate([
                'work_summary' => 'required|max:2500000',
                'date' => 'required',
            ]);

            $dailyUpdate = DailyUpdate::where('_id', $id)
                ->where('user_id', $user->id)
                ->first();

            if (!$dailyUpdate) {
                return $this->errorResponse('Daily update not found.', 404);
            }

            // Handle updated files (replace or merge existing)
            $uploadedFiles = $dailyUpdate->files ?? [];
            if ($request->hasFile('updateFiles')) {
                foreach ($request->file('updateFiles') as $file) {
                    $uploadedFiles[] = '/storage/' . $file->storeAs(
                        'DailyUpdates',
                        uniqid() . '.' . $file->getClientOriginalExtension(),
                        'public'
                    );
                }
            }

            // Update record
            $dailyUpdate->update([
                'work_summary' => $request->work_summary,
                'task_links' => json_decode($request->task_links ?? []),
                'date' => $request->date,
                'value' => $request->value ?? $dailyUpdate->value,
                'selected' => $request->selected ?? $dailyUpdate->selected,
                'needed' => $request->needed ?? $dailyUpdate->needed,
                'files' => $uploadedFiles,
                'modified_status' => 1, // Mark as modified
            ]);

            try {
                $notify_type = "Daily Update (Edited)";
                $notify_type_details_id = $dailyUpdate->_id;

                $info = [
                    "first_name" => $user->first_name,
                    "last_name" => $user->last_name,
                    "photo" => $user->profile->photo ?? '',
                    "info" => $dailyUpdate->work_summary,
                    "notify_type" => $notify_type,
                    "notify_type_details_id" => $notify_type_details_id,
                    "tenant_id" => $user->tenant_id
                ];

                $reporterIds = getReporterIds($user);
                $reporterUsers = User::whereIn("_id", $reporterIds)->get();
                $superiorUsers = User::admins()->get();
                $users = $reporterUsers->merge($superiorUsers);

                Notification::send($users, new Notifications($info));
                //  broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
            } catch (\Throwable $e) {
                // Optionally log $e
            }

            return $this->successResponse([],"Daily update updated successfully.", 200);
    }

     public function UpdateReply(Request $request){
          $user= $request->user();
            $request->validate([
                'update_reply' => 'required|max:2500000',
            ]);

            $dailyUpdate = DailyUpdate::where('_id', $request->id)
                ->where('user_id', $request->user()->id)
                ->first();

                $dailyUpdate->comments()->create([
                "body" => $request->update_reply,
                "user_id" => $request->user()->id,
            ]);

             $notify_type = "Daily Update Reply";
            $notify_type_details_id = $dailyUpdate->_id;
            $info = [
                "first_name" => $request->user()->first_name,
                "last_name" => $request->user()->last_name,
                "photo" => $request->user()->profile->photo ?? '',
                "info" => $dailyUpdate->summary,
                "message" => @$request->update_reply,
                "notify_type" => $notify_type,
                "notify_type_details_id" =>  $notify_type_details_id
            ];

         try{
           $users = null;
            if($user->role_id != 2 && $user->hasPermission('is_reporter')) {
               $users = User::whereIn("role_id",[2])->get();
            }elseif(!$user->hasPermission('is_reporter') && !$user->hasAllPermissions()) {
                 $reporterIds = getReporterIds($request->user());
                 $users  = User::WhereIn("_id",$reporterIds)->get();
            }elseif($user->hasAllPermissions()){
                 $users = User::admins()->get();
            }

               Notification::send($users, new Notifications($info));
           broadcast(new \App\Events\RealTimeMessageNotification("noti",$notify_type,$notify_type_details_id,now()))->toOthers();
         }catch(\Throwable  $e){
            // Optionally log $e
            Log::info(" ex...",[$e]);
            return $this->errorResponse([],"Failed to add daily update reply.", 500);
        }

        return $this->successResponse([],"Daily update reply added successfully.", 200);
    }




    public function sendDailyUpdateNotificationMail(
        $notify_type,$info,$sender_email,$receiver_email,$dailyUpdate){

          
        $email_template = $notify_type == 'Daily Update' ? 'emails.daily-update':'emails.reply-daily-update';
        $company_logo = HOST_URL.'/images/logo.png';

        $modified_status =  $dailyUpdate->modified_status ?? 0;

        $daily_update_attached_file = null;

        if($dailyUpdate->files!=null && $dailyUpdate->files!='null' && $dailyUpdate->files!=''){
            foreach($dailyUpdate->files as $key => $file){
                $dailyUpdate->files[$key] = $file;
            }
            $daily_update_attached_file = $dailyUpdate->files;
        }

        $TaskStatus = TaskStatus::all(['taskid','name']);
        $status = [];

        foreach($TaskStatus as $item){
            $status[$item->taskid] = $item->name ??'';
        }

        $user_primary_id = $update->user->_id ?? '';
        $update_user_full_name = ($update->user->first_name??'').' '.($update->user->last_name??'');
 

        if($notify_type == 'Daily Update')
        {       
            $sub =  $update_user_full_name.' : Daily Update of '. Carbon::parse($dailyUpdate->date)->format('d-m-Y')??''; 
            $data_arr = array(
                'name' => $info['first_name']." ".$info['last_name'],
                'update_link' => HOST_URL.'/members-daily-update-reports/'.  $user_primary_id.'/'.$info['notify_type_details_id'],
                'company_logo' =>   $company_logo,
                'work_summary' => $dailyUpdate->work_summary??'',
                'worksummary_attached_file' => $daily_update_attached_file ?? null,
                'jira_tickets' => $dailyUpdate->task_links??[],
                'needed' => $dailyUpdate->needed??'',
                'value' => $dailyUpdate->value??0,  
                'date' => Carbon::parse($dailyUpdate->date)->format('d-m-Y')??'',
                'designation' => $dailyUpdate->user->profile->getDesignation->name??'',
                'emp_id' => $dailyUpdate->user->profile->emp_id??'',
                'status' => $status,
                'modified_status' => $modified_status
            );
        }
        else{
       
        }
                 
        
     // dd( $data_arr, $sub,$email_template,$sender_email, $receiver_email);
     try{
       $res = Mail::send(['html' => $email_template], $data_arr, function ($message) use ($sender_email, $receiver_email,$info,$sub) {
            $message->from($sender_email);
            $message->subject($sub);
            $message->to($receiver_email);
        });
        }
        catch(\Exception $e){
            Log::info(" ex...",[$e]);
        }
       // dd($res);

    }
}
