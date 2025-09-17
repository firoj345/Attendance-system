<?php

namespace App\Http\Requests;

use Illuminate\Container\Attributes\Log;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;


class UpdateEmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
         $user = $this->route('user');
        $userId = $user ? $user->id : null;
        return [
            'first_name'               => 'required|string|max:50',
            'last_name'                 => 'required|string|max:50',
            'personal_email'           => 'required|email|unique:employees,personal_email,' . $userId . ',user_id',
            'phone_number'             => 'required|string|max:20',
            'whatsapp_number'          => 'nullable|string|max:20',
            'date_of_birth'            => 'required|date',
            'gender'                   => 'required|in:Male,Female,Other',
            'blood_group'              => 'required|string|max:5',
            'emergency_contact_name'   => 'nullable|string|max:50',
            'emergency_contact_number' => 'nullable|string|max:20',

            // 🏠 Address Details
            'flat'                     => 'required|string|max:100',
            'area'                     => 'required|string|max:100',
            'landmark'                 => 'nullable|string|max:100',
            'pincode'                  => 'required|string|max:10|regex:/^[0-9]{6}$/',
            'city'                     => 'required|string|max:50',
            'state'                    => 'required|string|max:50',
            'isPermanent'              => 'sometimes|boolean',
            'permanent_flat'           => 'required_unless:isPermanent,1',
            'permanent_area'           => 'required_unless:isPermanent,1',
            'permanent_landmark'       => 'required_unless:isPermanent,1',
            'permanent_pincode'        => 'required_unless:isPermanent,1',
            'permanent_city'           => 'required_unless:isPermanent,1',
            'permanent_state'          => 'required_unless:isPermanent,1',

             // 🧾 Work Details
            'employee_id' => [
                    'required',
                    'string',
                    Rule::unique('employees', 'emp_id')->ignore($userId, 'user_id'),
                ],
            'official_email' => [
                            'required',
                            'email',
                            Rule::unique('users', 'email')->ignore($userId, 'id'),
                        ],
            'department'               => 'required',
            'role'                     => 'required|exists:roles,name',
            'designation'              => 'required|string',
            'joining_date'            => 'required|date|after:date_of_birth',
            'reporter'                 => 'nullable|string|max:255',
            'work_mode'                => 'required|string',
            'office_location'          => 'required|string',
            'employee_type'            => 'required|string',
            'confirmation_date'        => 'nullable|date',
            'notice_period_start_date'  => 'nullable|date',
            'notice_period_end_date'    => 'nullable|date|after_or_equal:notice_period_start_date',
            // 🔐 System Access
            'login_email' => [
                    'required',
                    'email',
                    Rule::unique('users', 'email')->ignore($userId, 'id'),
                ],
            'temporary_password'       => 'nullable|string|min:8',
            'role_based_access'        => 'nullable|string',
            'employee_status'          => 'required|in:Active,Inactive',

            // 📂 Documents
            'resume_cv' => 'sometimes|mimes:jpg,jpeg,png,csv,txt,xlx,xls,pdf,doc,docs,string|max:2048',
            'id_proof' => 'sometimes|mimes:jpg,jpeg,png,csv,txt,xlx,xls,pdf,doc,docs,string|max:2048',
            'offer_letter' => 'sometimes|mimes:jpg,jpeg,png,csv,txt,xlx,xls,pdf,doc,docs,string|max:2048',

        ];
    }

    
    public function withValidator($validator)
    {
        $validator->sometimes('confirmation_date', 'required|date', function () {
            return $this->employee_type === 'Confirm';
        });

        $validator->sometimes('notice_period_start_date', 'required|date', function () {
            return $this->employee_type === 'Notice period';
        });

        $validator->sometimes('notice_period_end_date', 'nullable|date|after_or_equal:notice_period_start_date', function () {
            return $this->employee_type === 'Notice period';
        });
    }

     public function messages()
    {
        return [
            'joining_date.after' => 'Joining date must be after the date of birth.',
            'pincode.regex' => 'Pincode must be a 6-digit number.',
            'shift_out.after' => 'Shift out time must be after shift in.',
        ];
    }
}
