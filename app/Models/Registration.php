<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Registration extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'registration_number',
        'college_exam_number',
        'first_name',
        'last_name',
        'date_of_birth',
        'gender',
        'phone',
        'email',
        'address',
        'city',
        'country',
        'national_id',
        'national_id_type',
        'national_id_expiry_date',
        'program_id',
        'program_name',
        'department',
        'intake',
        'current_year',
        'current_semester',
        'academic_year',
        'student_status',
        'study_mode',
        'guardian_name',
        'guardian_phone',
        'guardian_email',
        'guardian_relationship',
        'guardian_address',
        'status',
        'import_batch',
        'rejection_reason',
        'submitted_at',
        'approved_at',
        'reviewed_at',
    ];

    /**
     * Details a student must have on file. Bulk imports leave these empty, so the
     * student completes them on first login. (key => label)
     */
    public const PROFILE_FIELDS = [
        'phone' => 'Phone',
        'email' => 'Contact email',
        'gender' => 'Gender',
        'date_of_birth' => 'Date of birth',
        'national_id' => 'National ID',
        'address' => 'Address',
        'city' => 'City',
        'country' => 'Country',
        'guardian_name' => 'Guardian name',
        'guardian_phone' => 'Guardian phone',
        'guardian_relationship' => 'Guardian relationship',
        'guardian_address' => 'Guardian address',
    ];

    /** Keys of PROFILE_FIELDS that are still empty. */
    public function missingProfileFields(): array
    {
        return array_values(array_filter(
            array_keys(self::PROFILE_FIELDS),
            fn ($field) => blank($this->{$field})
        ));
    }

    protected $casts = [
        'date_of_birth' => 'date',
        'national_id_expiry_date' => 'date',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function program()
    {
        return $this->belongsTo(Program::class);
    }

    public function academicQualifications()
    {
        return $this->hasMany(AcademicQualification::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function isApproved()
    {
        return $this->status === 'approved';
    }

    public function getFullNameAttribute()
    {
        return "{$this->first_name} {$this->last_name}";
    }
}
