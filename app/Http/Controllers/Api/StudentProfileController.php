<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Registration;
use Illuminate\Http\Request;

/**
 * A registered student completing their own details (first login after a bulk
 * import leaves most of them empty). Only the student's own approved
 * registration can be touched, and only the personal / guardian fields below;
 * registration number, exam number, program and status stay with the admin.
 */
class StudentProfileController extends Controller
{
    public function show(Request $request)
    {
        $registration = $this->registrationFor($request);

        if (!$registration) {
            return response()->json(['message' => 'No registration found for this account.'], 404);
        }

        return response()->json($this->payload($registration));
    }

    public function update(Request $request)
    {
        $registration = $this->registrationFor($request);

        if (!$registration) {
            return response()->json(['message' => 'No registration found for this account.'], 404);
        }

        $validated = $request->validate([
            'phone' => 'required|string|min:7|max:30',
            'email' => 'required|email|max:255',
            'gender' => 'required|in:male,female,other',
            'date_of_birth' => 'required|date|before:today',
            'national_id' => 'required|string|min:5|max:255',
            'national_id_type' => 'nullable|in:passport,national_id,birth_certificate',
            'address' => 'required|string|min:3|max:255',
            'city' => 'required|string|min:2|max:255',
            'country' => 'required|string|min:2|max:255',
            'guardian_name' => 'required|string|min:2|max:255',
            'guardian_phone' => 'required|string|min:7|max:30',
            'guardian_email' => 'nullable|email|max:255',
            'guardian_relationship' => 'required|string|min:2|max:255',
            'guardian_address' => 'required|string|min:3|max:255',
        ]);

        $registration->update($validated);

        return response()->json($this->payload($registration->fresh()) + ['message' => 'Your details have been saved.']);
    }

    private function registrationFor(Request $request): ?Registration
    {
        $user = $request->user();

        if ($user->role !== 'student') {
            abort(403, 'Only students have a profile to complete.');
        }

        return Registration::where('user_id', $user->id)->where('status', 'approved')->latest('id')->first();
    }

    private function payload(Registration $registration): array
    {
        return [
            'registration' => $registration->only([
                'registration_number', 'college_exam_number', 'first_name', 'last_name', 'program_name',
                'current_year', 'current_semester', 'academic_year', 'student_status',
                ...array_keys(Registration::PROFILE_FIELDS), 'national_id_type', 'guardian_email',
            ]),
            'missing' => $registration->missingProfileFields(),
            'labels' => Registration::PROFILE_FIELDS,
        ];
    }
}
