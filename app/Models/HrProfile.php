<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class HrProfile extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id', 'first_name', 'last_name', 'phone', 'unit', 'lecturer_accreditation', 'employee_number', 'department_id', 'position_title',
        'employment_type', 'date_of_employment', 'contract_start_date',
        'contract_end_date', 'employment_status', 'qualification_summary',
        'emergency_contact_name', 'emergency_contact_phone', 'notes',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'date_of_employment' => 'date',
        'contract_start_date' => 'date',
        'contract_end_date' => 'date',
    ];

    public const LECTURER_ACCREDITATIONS = ['none', 'nactvet', 'veta', 'both'];

    public const EMPLOYMENT_TYPES = ['full_time', 'permanent', 'contract', 'part_time', 'visiting', 'intern', 'other'];

    /** Name from the login account when there is one, otherwise from the profile itself. */
    public function getDisplayNameAttribute(): string
    {
        if ($this->user) {
            return trim($this->user->first_name . ' ' . $this->user->last_name);
        }

        return trim($this->first_name . ' ' . $this->last_name);
    }

    /**
     * Shared by the list, export and reports so every place filters the same way.
     * Accepted keys: search, department_id, employment_type, employment_status,
     * lecturer ('any' = NACTVET or VETA, or none|nactvet|veta|both), unit.
     */
    public function scopeFilter($query, array $f)
    {
        $filled = fn ($k) => isset($f[$k]) && $f[$k] !== '' && $f[$k] !== null;

        if ($filled('search')) {
            $search = $f['search'];
            $query->where(function ($q) use ($search) {
                $q->where('employee_number', 'like', "%{$search}%")
                    ->orWhere('position_title', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('unit', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%"))
                    ->orWhereHas('department', fn ($dq) => $dq->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"));
            });
        }

        foreach (['department_id', 'employment_type', 'employment_status'] as $key) {
            if ($filled($key)) {
                $query->where($key, $f[$key]);
            }
        }

        if ($filled('unit')) {
            $query->where('unit', 'like', '%' . $f['unit'] . '%');
        }

        if ($filled('lecturer')) {
            $f['lecturer'] === 'any'
                ? $query->where('lecturer_accreditation', '!=', 'none')
                : $query->where('lecturer_accreditation', $f['lecturer']);
        }

        return $query;
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function documents()
    {
        return $this->hasMany(HrDocument::class, 'hr_profile_id');
    }

    public function leaveRecords()
    {
        return $this->hasMany(HrLeaveRecord::class, 'hr_profile_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}