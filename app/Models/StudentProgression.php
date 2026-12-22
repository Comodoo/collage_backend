<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentProgression extends Model
{
    protected $fillable = [
        'registration_id', 'action', 'from_year', 'from_semester', 'from_status',
        'to_year', 'to_semester', 'to_status', 'academic_year', 'override',
        'bills_created', 'reason', 'performed_by',
    ];

    protected $casts = ['override' => 'boolean'];

    public function registration()
    {
        return $this->belongsTo(Registration::class);
    }

    public function performer()
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
