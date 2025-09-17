<?php

namespace App\Http\Controllers\Api;

use Exception;
use App\Models\User;
use App\Models\Employee;
use App\Models\ManageShift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;

class ProfileController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    public function updateManageShifts(Request $request){

        $user_id              =   $request->user_id ?? '';
        $tenant_id            =   $request->tenant_id ?? '';
        $shift_start_from     =   $request->shift_start_from ?? date('d-m-Y');
        $shift_end_to         =   $request->shift_end_to ?? '';
        $custom_shift_start   =   $request->custom_shift_start ?? '';
        $custom_shift_end     =   $request->custom_shift_end ?? '';
        $shiftType            =   $request->shiftType ?? '';
        $dayDiff              =   0;

        if($user_id  == ''){
            return response()->json([
                'status'    =>  false,
                'message'   =>  'Please provide user id'
            ],200);
        }

        $user  = User::where('_id',$user_id)->where('tenant_id', $tenant_id)->first();
        if(empty($user)){
            if($user_id  == ''){
                return response()->json([
                    'status'    =>  false,
                    'message'   =>  'User not found'
                ],200);
            }
        }
        $employee = Employee::where('user_id',$user_id)->where('tenant_id', $tenant_id)->first();

        if(empty($employee)){
            return response()->json([
                'status'    =>  false,
                'message'   =>  'Employee not found'
            ],200);
        }
        if($shift_end_to !='' || $shift_end_to !=null){
            $datetime1 = date_create($shift_start_from);
            $datetime2 = date_create($shift_end_to);
            $interval = date_diff($datetime1, $datetime2);
            $dayDiff  = $interval->days;
        }
        $count          =   0;
        $update_count   =   0;

        for($i=0; $i<$dayDiff +1; $i++){
            $shift_date             =   $shift_start_from;
            $from_date              =   date('d-m-Y',strtotime($shift_start_from));
          
            $check_data_existOrnot  =   ManageShift::where('user_id',$user_id)->where('tenant_id', $tenant_id)->where('shift_date',$from_date)->first();


            $session = DB::getMongoClient()->startSession();
            $session->startTransaction();


            try{

                if(!empty($check_data_existOrnot)){
                    $update_shift               =   $check_data_existOrnot->update([
                        'shift_type'            =>  $shiftType,
                        'custom_shift_start'    =>  $custom_shift_start,
                        'custom_shift_end'      =>  $custom_shift_end,
                    ]);
                    $update_count++;
                }
                else{

                    $create_manage_shift    =   ManageShift::create([
                        'user_id'               =>  $user_id,
                        'tenant_id'             =>  $tenant_id,
                        'shift_date'            =>  date("d-m-Y",strtotime($from_date)),
                        'shift_type'            =>  $shiftType,
                        'custom_shift_start'    =>  $custom_shift_start,
                        'custom_shift_end'      =>  $custom_shift_end,
                        'status'                =>  1
                    ]);
                    $count++;
                }
                $session->commitTransaction();
            }
            catch(Exception $e){
                $session->abortTransaction();
            }
            $shift_start_from    =   date('d-m-Y H:i:s',strtotime($shift_start_from.' + 1 days '));

        }

        return response()->json([
            'status'    =>  true,
            'message'   =>  'Shift created successfully'
        ],200);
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
