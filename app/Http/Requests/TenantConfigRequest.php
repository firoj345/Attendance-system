<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TenantConfigRequest extends FormRequest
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
        return [
        'shift_type' => 'sometimes|array',
        'shift_type.*' => 'in:day,night,late,general',

        'employee_types' => 'sometimes|array',
        'employee_types.*' => 'string',

        'employee_type_rules' => 'sometimes|array',
        'employee_type_rules.probation_period_days' => 'sometimes|integer|min:0',
        'employee_type_rules.notice_period_days' => 'sometimes|integer|min:0',

        'short_break_duration_min' => 'sometimes|integer|min:0',
        'long_break_duration_min' => 'sometimes|integer|min:0',
        'restroom_break' => 'sometimes|boolean',
        'restroom_break_duration_min' => 'sometimes|integer|min:0',
        'max_allow_restroom' => 'sometimes|integer|min:0',
        'break_duration_min' => 'sometimes|integer|min:0',
        'max_daily_break_minutes' => 'sometimes|integer|min:0',

        'thresholds_enabled' => 'sometimes|boolean',
        'grace_period_enabled' => 'sometimes|boolean',
        'grace_period' => 'sometimes|integer|min:0',

        'half_day_threshold' => 'sometimes|integer|min:0',

        'full_day_threshold' => 'sometimes|integer|min:0',

        'weekly_offs' => 'sometimes|array',
        'weekly_offs.*' => 'in:mon,tue,wed,thu,fri,sat,sun',

        'salary_hold_day' => 'sometimes|integer|min:0',

        'leave_types' => 'sometimes|array',
        'leave_types.*.name' => 'required_with:leave_types|string',
        'leave_types.*.max_days' => 'required_with:leave_types|integer|min:0',

        'session_hours' => 'sometimes|string|min:0',
        'working_hours' => 'sometimes|string|min:0',
    ];
    }
}
