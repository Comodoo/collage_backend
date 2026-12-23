<?php

namespace App\Http\Requests\Hr;

use Illuminate\Foundation\Http\FormRequest;

class StoreHrProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAction('hr', 'create') ?? false;
    }

    public function rules(): array
    {
        return [
            // A login account is optional: staff without one are described by name + phone.
            'user_id' => ['nullable', 'integer', 'exists:users,id', 'unique:hr_profiles,user_id'],
            'first_name' => ['required_without:user_id', 'nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'unit' => ['nullable', 'string', 'max:255'],
            'lecturer_accreditation' => ['sometimes', 'in:none,nactvet,veta,both'],
            // Left blank, a number is generated.
            'employee_number' => ['nullable', 'string', 'max:100', 'unique:hr_profiles,employee_number'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'position_title' => ['required', 'string', 'max:255'],
            'employment_type' => ['required', 'in:full_time,permanent,contract,part_time,visiting,intern,other'],
            'date_of_employment' => ['nullable', 'date'],
            'contract_start_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:contract_start_date'],
            'employment_status' => ['sometimes', 'in:active,on_leave,suspended,resigned,terminated,retired'],
            'qualification_summary' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
        ];
    }
}