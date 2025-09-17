<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DepartmentRequest extends FormRequest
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
            'name' => 'required|string',
            'tenant_id' => 'required|exists:tenants,_id'
        ];
    }
     public function messages(): array
    {
        return [
            'name.required' => 'Department name is required.',
            'name.string' => 'Department name must be a string.',
            'name.max' => 'Department name cannot exceed 255 characters.',
            'tenant_id.required' => 'Tenant ID is required.',
            'tenant_id.exists' => 'The selected tenant does not exist.'
        ];
    }
}
