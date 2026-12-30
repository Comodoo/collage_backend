<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicQualification;
use App\Models\Document;
use App\Models\ExamResult;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RegistrationController extends Controller
{
    public function index(Request $request)
    {
        $query = Registration::with(['academicQualifications', 'payments', 'documents']);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        } elseif (!$request->boolean('include_drafts')) {
            // Imported drafts are admin working data, not students yet.
            $query->where('status', '!=', 'draft');
        }

        if ($request->user()->isStudent()) {
            $query->where('user_id', $request->user()->id);
        }

        // Heads of department only see students of their own department's programs.
        if (($departmentIds = $request->user()->restrictedDepartmentIds()) !== null) {
            $query->whereIn('program_id', \App\Models\Program::whereIn('department_id', $departmentIds)->select('id'));
        }

        $perPage = min((int) $request->input('per_page', 100), 500);

        return response()->json($query->orderBy('created_at', 'desc')->paginate($perPage));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'date_of_birth' => 'required|date',
            'gender' => 'required|in:male,female,other',
            'national_id' => 'required|string|min:8',
            'national_id_type' => 'nullable|in:passport,national_id,birth_certificate',
            'national_id_expiry_date' => 'nullable|date',
            'phone' => 'required|string|min:10',
            'email' => 'required|email',
            'address' => 'required|string|min:5',
            'city' => 'required|string|min:2',
            'country' => 'required|string|min:2',
            'academic_qualifications' => 'required|array|min:1',
            'academic_qualifications.*.level' => 'required|in:o_level,a_level,certificate,diploma,degree,other',
            'academic_qualifications.*.institution_name' => 'required|string|min:2',
            'academic_qualifications.*.institution_address' => 'required|string|min:5',
            'academic_qualifications.*.country' => 'required|string|min:2',
            'academic_qualifications.*.start_date' => 'required|date',
            'academic_qualifications.*.end_date' => 'required|date',
            'academic_qualifications.*.examination_board' => 'nullable|string',
            'academic_qualifications.*.index_number' => 'nullable|string',
            'academic_qualifications.*.grade' => 'nullable|string',
            'academic_qualifications.*.gpa' => 'nullable|numeric',
            'academic_qualifications.*.major' => 'nullable|string',
            'program_id' => 'required|exists:programs,id',
            'guardian_name' => 'required|string|min:2',
            'guardian_phone' => 'required|string|min:10',
            'guardian_email' => 'nullable|email',
            'guardian_relationship' => 'required|string|min:2',
            'guardian_address' => 'required|string|min:5',
            'documents' => 'nullable|array',
            'documents.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $program = Program::findOrFail($validated['program_id']);

        DB::beginTransaction();

        try {
            $registration = Registration::create([
                'user_id' => $request->user()->id,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'date_of_birth' => $validated['date_of_birth'],
                'gender' => $validated['gender'],
                'national_id' => $validated['national_id'],
                'national_id_type' => $validated['national_id_type'] ?? 'national_id',
                'national_id_expiry_date' => $validated['national_id_expiry_date'] ?? null,
                'phone' => $validated['phone'],
                'email' => $validated['email'],
                'address' => $validated['address'],
                'city' => $validated['city'],
                'country' => $validated['country'],
                'program_id' => $validated['program_id'],
                'program_name' => $program->name,
                'department' => $program->department ? $program->department->name : 'N/A',
                'intake' => 'Main Intake', // Default or removed from DB later
                'study_mode' => 'full_time', // Default or removed from DB later
                'guardian_name' => $validated['guardian_name'],
                'guardian_phone' => $validated['guardian_phone'],
                'guardian_email' => $validated['guardian_email'] ?? '',
                'guardian_relationship' => $validated['guardian_relationship'],
                'guardian_address' => $validated['guardian_address'],
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            // Create academic qualifications
            foreach ($validated['academic_qualifications'] as $qual) {
                AcademicQualification::create([
                    'registration_id' => $registration->id,
                    'level' => $qual['level'],
                    'institution_name' => $qual['institution_name'],
                    'institution_address' => $qual['institution_address'],
                    'country' => $qual['country'],
                    'start_date' => $qual['start_date'],
                    'end_date' => $qual['end_date'],
                    'examination_board' => $qual['examination_board'] ?? null,
                    'index_number' => $qual['index_number'] ?? null,
                    'grade' => $qual['grade'] ?? null,
                    'gpa' => $qual['gpa'] ?? null,
                    'major' => $qual['major'] ?? null,
                ]);
            }

            // Handle document uploads
            if ($request->hasFile('documents')) {
                foreach ($request->file('documents') as $file) {
                    $path = $file->store('documents/' . $registration->id, 'local');
                    Document::create([
                        'registration_id' => $registration->id,
                        'type' => 'other',
                        'original_name' => $file->getClientOriginalName(),
                        'file_path' => $path,
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            $this->generateSemesterOneBills($registration);

            DB::commit();

            return response()->json([
                'message' => 'Registration submitted successfully',
                'registration' => $registration->load(['academicQualifications', 'documents', 'payments']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            file_put_contents(storage_path('logs/my_error.log'), $e->getMessage() . "\n" . $e->getTraceAsString());
            return response()->json([
                'message' => 'Registration failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Request $request, $id)
    {
        $registration = Registration::with(['academicQualifications', 'payments', 'documents', 'user'])
            ->findOrFail($id);

        if (!$request->user()->managesProgram($registration->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        // Check authorization
        if ($request->user()->isStudent() && $registration->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json($registration);
    }


    public function approve(Request $request, $id)
    {
        $registration = Registration::findOrFail($id);

        if (!$request->user()->managesProgram($registration->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        try {
            $result = $this->approveOne($registration);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to approve registration', 'error' => $e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Registration approved successfully',
            'registration' => $registration->fresh(),
            'login_created' => $result['login_created'],
            'login_email' => $result['login_email'],
        ]);
    }

    public function reject(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:5',
        ]);

        $registration = Registration::findOrFail($id);

        if (!$request->user()->managesProgram($registration->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        try {
            $this->rejectOne($registration, $validated['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Registration rejected',
            'registration' => $registration,
        ]);
    }

    /**
     * Edit any registration field. Every field is optional and may be cleared;
     * status is deliberately not editable here (use approve / reject).
     */
    public function update(Request $request, $id)
    {
        $registration = Registration::findOrFail($id);

        if (!$request->user()->managesProgram($registration->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        $validated = $request->validate([
            'first_name' => 'sometimes|nullable|string|max:255',
            'last_name' => 'sometimes|nullable|string|max:255',
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:255', \Illuminate\Validation\Rule::unique('registrations', 'registration_number')->ignore($registration->id)],
            'college_exam_number' => 'sometimes|nullable|string|max:255',
            'date_of_birth' => 'sometimes|nullable|date',
            'gender' => 'sometimes|nullable|in:male,female,other',
            'national_id' => 'sometimes|nullable|string|max:255',
            'national_id_type' => 'sometimes|nullable|in:passport,national_id,birth_certificate',
            'national_id_expiry_date' => 'sometimes|nullable|date',
            'phone' => 'sometimes|nullable|string|max:255',
            'email' => 'sometimes|nullable|email|max:255',
            'address' => 'sometimes|nullable|string|max:255',
            'city' => 'sometimes|nullable|string|max:255',
            'country' => 'sometimes|nullable|string|max:255',
            'program_id' => 'sometimes|nullable|exists:programs,id',
            'intake' => 'sometimes|nullable|string|max:255',
            'study_mode' => 'sometimes|nullable|in:full_time,part_time,distance_learning',
            'guardian_name' => 'sometimes|nullable|string|max:255',
            'guardian_phone' => 'sometimes|nullable|string|max:255',
            'guardian_email' => 'sometimes|nullable|email|max:255',
            'guardian_relationship' => 'sometimes|nullable|string|max:255',
            'guardian_address' => 'sometimes|nullable|string|max:255',
        ]);

        if (array_key_exists('program_id', $validated)) {
            $program = $validated['program_id'] ? Program::with('department')->find($validated['program_id']) : null;
            $validated['program_name'] = $program?->name;
            $validated['department'] = $program?->department?->name;
        }

        $registration->update($validated);

        return response()->json([
            'message' => 'Registration updated',
            'registration' => $registration->fresh(['academicQualifications', 'payments', 'documents']),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $registration = Registration::findOrFail($id);

        if (!$request->user()->managesProgram($registration->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        try {
            $this->deleteOne($registration);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Registration deleted']);
    }

    /**
     * Bulk import: every row becomes a `draft`. Nothing is required, so a
     * sparse spreadsheet imports fine and missing values stay null for the
     * admin to complete one by one. Rows that duplicate an existing
     * registration (same email or national ID) are skipped and reported.
     */
    public function bulkImport(Request $request)
    {
        $request->validate([
            'rows' => 'required|array|min:1|max:1000',
            'rows.*' => 'array',
        ]);

        $programs = Program::with('department')->get();
        $programIndex = [];
        foreach ($programs as $program) {
            $programIndex[Str::lower(trim((string) $program->code))] = $program;
            $programIndex[Str::lower(trim((string) $program->name))] = $program;
        }

        $seenEmails = Registration::whereNotNull('email')->pluck('email')->map(fn ($e) => Str::lower($e))->flip()->all();
        $seenIds = Registration::whereNotNull('national_id')->pluck('national_id')->map(fn ($n) => Str::lower($n))->flip()->all();

        $seenRegNos = Registration::whereNotNull('registration_number')->pluck('registration_number')->map(fn ($n) => Str::lower($n))->flip()->all();
        $seenExamNos = Registration::whereNotNull('college_exam_number')->pluck('college_exam_number')->map(fn ($n) => Str::lower($n))->flip()->all();

        $batch = 'IMP-' . now()->format('YmdHis');
        $created = [];
        $skipped = [];

        DB::beginTransaction();

        try {
            foreach ($request->input('rows') as $index => $raw) {
                $rowNumber = (int) ($raw['_row'] ?? $index + 2);
                $data = $this->normalizeImportRow($raw, $programIndex);

                $hasContent = collect($data)->except(['program_id', 'program_name', 'department'])->filter()->isNotEmpty();
                if (!$hasContent) {
                    $skipped[] = ['row' => $rowNumber, 'reason' => 'Row is empty'];
                    continue;
                }

                $email = $data['email'] ? Str::lower($data['email']) : null;
                $nid = $data['national_id'] ? Str::lower($data['national_id']) : null;
                $regNo = $data['registration_number'] ? Str::lower($data['registration_number']) : null;
                $examNo = $data['college_exam_number'] ? Str::lower($data['college_exam_number']) : null;

                if ($email && isset($seenEmails[$email])) {
                    $skipped[] = ['row' => $rowNumber, 'reason' => "Email {$data['email']} is already registered or repeated in the file"];
                    continue;
                }
                if ($nid && isset($seenIds[$nid])) {
                    $skipped[] = ['row' => $rowNumber, 'reason' => "National ID {$data['national_id']} is already registered or repeated in the file"];
                    continue;
                }

                if ($regNo && isset($seenRegNos[$regNo])) {
                    $skipped[] = ['row' => $rowNumber, 'reason' => "Registration number {$data['registration_number']} already exists or is repeated in the file"];
                    continue;
                }
                if ($examNo && isset($seenExamNos[$examNo])) {
                    $skipped[] = ['row' => $rowNumber, 'reason' => "College exam number {$data['college_exam_number']} already exists or is repeated in the file"];
                    continue;
                }

                $registration = Registration::create($data + [
                    'user_id' => null,
                    'status' => 'draft',
                    'import_batch' => $batch,
                ]);

                if ($email) $seenEmails[$email] = true;
                if ($nid) $seenIds[$nid] = true;
                if ($regNo) $seenRegNos[$regNo] = true;
                if ($examNo) $seenExamNos[$examNo] = true;

                $created[] = ['row' => $rowNumber, 'id' => $registration->id];
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Import failed, nothing was saved', 'error' => $e->getMessage()], 500);
        }

        return response()->json([
            'message' => count($created) . ' student(s) saved as drafts',
            'batch' => $batch,
            'created' => count($created),
            'skipped' => $skipped,
        ], 201);
    }

    /**
     * Apply one action to many registrations. Each id succeeds or fails on its
     * own, so one bad row never blocks the rest.
     */
    public function bulkAction(Request $request)
    {
        $validated = $request->validate([
            'action' => 'required|in:approve,reject,delete',
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer',
            'reason' => 'required_if:action,reject|nullable|string|min:5',
        ]);

        // The route only checks approve; reject and delete need their own permission.
        $user = $request->user();
        $needed = ['approve' => 'approve', 'reject' => 'reject', 'delete' => 'delete'][$validated['action']];
        if (!$user->isAdmin() && !app(\App\Services\PermissionService::class)->can($user, 'registrations', $needed)) {
            return response()->json(['message' => "Missing permission: registrations.{$needed}."], 403);
        }

        $results = [];

        $registrations = Registration::whereIn('id', $validated['ids'])->orderBy('id')->get();

        $existingIds = $registrations->pluck('id')->all();

        // Heads of department can only act on their own department's students.
        $outside = $registrations->reject(fn ($r) => $user->managesProgram($r->program_id));
        $registrations = $registrations->reject(fn ($r) => $outside->contains('id', $r->id))->values();

        foreach (array_diff($validated['ids'], $existingIds) as $missingId) {
            $results[] = ['id' => $missingId, 'name' => "Registration #{$missingId}", 'ok' => false, 'message' => 'Not found (it may already have been deleted).'];
        }

        foreach ($outside as $o) {
            $results[] = ['id' => $o->id, 'name' => trim("{$o->first_name} {$o->last_name}"), 'ok' => false, 'message' => 'Not in your department.'];
        }

        foreach ($registrations as $registration) {
            $name = trim("{$registration->first_name} {$registration->last_name}") ?: "Registration #{$registration->id}";

            try {
                $extra = [];

                if ($validated['action'] === 'approve') {
                    $outcome = $this->approveOne($registration);
                    $extra = [
                        'registration_number' => $registration->fresh()->registration_number,
                        'email' => $registration->email,
                        'login_email' => $outcome['login_email'],
                        'login_created' => $outcome['login_created'],
                    ];
                } elseif ($validated['action'] === 'reject') {
                    $this->rejectOne($registration, $validated['reason']);
                } else {
                    $this->deleteOne($registration);
                }

                $results[] = ['id' => $registration->id, 'name' => $name, 'ok' => true] + $extra;
            } catch (\DomainException $e) {
                $results[] = ['id' => $registration->id, 'name' => $name, 'ok' => false, 'message' => $e->getMessage()];
            } catch (\Exception $e) {
                $results[] = ['id' => $registration->id, 'name' => $name, 'ok' => false, 'message' => 'Unexpected error: ' . $e->getMessage()];
            }
        }

        $succeeded = collect($results)->where('ok', true)->count();

        return response()->json([
            'message' => "{$succeeded} of " . count($results) . ' completed',
            'results' => $results,
        ]);
    }

    // ------------------------------------------------------------------
    // Shared workflow steps
    // ------------------------------------------------------------------

    /**
     * Register a draft or pending student: make sure they have a login, give
     * them a registration number and generate their first-semester bills.
     * Throws DomainException for problems the admin can fix.
     *
     * @return array{login_created: bool, login_email: string}
     */
    private function approveOne(Registration $registration): array
    {
        if (!in_array($registration->status, ['draft', 'pending'], true)) {
            throw new \DomainException("Only draft or pending registrations can be approved (this one is {$registration->status}).");
        }

        $missing = [];
        foreach (['first_name' => 'first name', 'last_name' => 'last name', 'program_id' => 'program'] as $field => $label) {
            if (blank($registration->{$field})) {
                $missing[] = $label;
            }
        }
        // The student signs in with their email, or with an address generated from their registration number.
        if (blank($registration->email) && blank($registration->registration_number)) {
            $missing[] = 'email (or a registration number to sign in with)';
        }
        if ($missing) {
            throw new \DomainException('Missing required information: ' . implode(', ', $missing) . '.');
        }

        $generatedLogin = blank($registration->email);
        $loginEmail = $generatedLogin ? $this->loginEmailFromRegistrationNumber($registration->registration_number) : $registration->email;

        return DB::transaction(function () use ($registration, $loginEmail, $generatedLogin) {
            $loginCreated = false;

            if (!$registration->user_id) {
                $user = User::where('email', $loginEmail)->first();

                if ($user && $user->role !== 'student') {
                    throw new \DomainException("{$loginEmail} already belongs to a staff account.");
                }

                // A generated address must belong to exactly one student.
                if ($user && $generatedLogin && Registration::where('user_id', $user->id)->where('id', '!=', $registration->id)->exists()) {
                    throw new \DomainException("The sign-in {$loginEmail} is already used by another student. Give this student an email instead.");
                }

                if (!$user) {
                    // Shared default password for newly registered students; they can change it after logging in.
                    $loginCreated = true;
                    $user = User::create([
                        'first_name' => $registration->first_name,
                        'last_name' => $registration->last_name,
                        'email' => $loginEmail,
                        'password' => User::DEFAULT_STUDENT_PASSWORD,
                        'must_change_password' => true,
                        'role' => 'student',
                        'phone' => $registration->phone,
                        'date_of_birth' => $registration->date_of_birth,
                        'gender' => $registration->gender,
                    ]);
                }

                $registration->user_id = $user->id;
            }

            if (blank($registration->program_name) && $registration->program_id) {
                $program = Program::with('department')->find($registration->program_id);
                $registration->program_name = $program?->name;
                $registration->department = $program?->department?->name;
            }

            $registration->fill([
                'status' => 'approved',
                // A number supplied at import (e.g. NACTE) is kept; otherwise one is generated.
                'registration_number' => $registration->registration_number ?: $this->nextRegistrationNumber(),
                'approved_at' => now(),
                'reviewed_at' => now(),
                'submitted_at' => $registration->submitted_at ?? now(),
            ])->save();

            if (!$registration->payments()->exists()) {
                $this->generateSemesterOneBills($registration);
            }

            return ['login_created' => $loginCreated, 'login_email' => $loginEmail];
        });
    }

    /** NS1819/0046/2019 -> ns1819-0046-2019@<student_login_domain> */
    private function loginEmailFromRegistrationNumber(string $registrationNumber): string
    {
        $local = trim(preg_replace('/[^a-z0-9]+/', '-', Str::lower($registrationNumber)), '-');

        return $local . '@' . config('app.student_login_domain');
    }

    private function rejectOne(Registration $registration, string $reason): void
    {
        if (!in_array($registration->status, ['draft', 'pending'], true)) {
            throw new \DomainException("Only draft or pending registrations can be rejected (this one is {$registration->status}).");
        }

        $registration->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'reviewed_at' => now(),
        ]);
    }

    private function deleteOne(Registration $registration): void
    {
        // Money and grades are records, not data to clean up: they block deletion.
        if ($registration->payments()->where('status', 'completed')->exists()) {
            throw new \DomainException('This student has completed payments, which are financial records, so they cannot be deleted.');
        }

        if ($registration->user_id && ExamResult::where('student_id', $registration->user_id)->exists()) {
            throw new \DomainException('This student has exam results, which are academic records, so they cannot be deleted.');
        }

        // Only this registration's own files; never a whole folder keyed by id.
        $files = $registration->documents()->pluck('file_path')->filter()->all();

        DB::transaction(function () use ($registration) {
            $userId = $registration->user_id;

            $registration->delete(); // qualifications, unpaid bills and documents cascade

            // Remove the student's login too, but only when it is a student account
            // that no other registration uses (never staff, never a shared account).
            if ($userId) {
                $user = User::find($userId);
                if ($user && $user->role === 'student' && !Registration::where('user_id', $userId)->exists()) {
                    $user->tokens()->delete();
                    $user->delete();
                }
            }
        });

        Storage::disk('local')->delete($files);
    }

    /** Next free ZMS-YY-01-NNNN number. Call inside a transaction. */
    private function nextRegistrationNumber(): string
    {
        $prefix = 'ZMS-' . date('y') . '-01-';

        $last = Registration::where('registration_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('registration_number')
            ->value('registration_number');

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** Auto-generate Semester 1 bills from the configured Fees table. */
    private function generateSemesterOneBills(Registration $registration): void
    {
        $applicableFees = \App\Models\Fee::where('is_active', true)
            ->where(function ($query) use ($registration) {
                $query->whereNull('program_id')
                      ->orWhere('program_id', $registration->program_id);
            })
            ->get();

        foreach ($applicableFees as $feeModel) {
            // Generate a bill if semester 1 amount is greater than 0
            if ($feeModel->semester_1_amount > 0) {
                $controlNumber = 'CN' . now()->year . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);

                $feeType = \App\Services\TermBilling::feeType($feeModel);

                Payment::create([
                    'registration_id' => $registration->id,
                    'student_id' => $registration->user_id,
                    'fee_type' => $feeType,
                    'description' => $feeModel->name . ' (Semester 1)',
                    'amount' => $feeModel->semester_1_amount,
                    'currency' => $feeModel->currency ?? 'TSH',
                    'control_number' => $controlNumber,
                    'method' => 'bank_transfer', // Default pending method
                    'status' => 'pending',
                ]);
            }
        }
    }

    /** Turn a loosely-typed spreadsheet row into registration columns; anything unusable becomes null. */
    private function normalizeImportRow(array $raw, array $programIndex): array
    {
        $text = function ($key) use ($raw) {
            $v = $raw[$key] ?? null;
            if (is_array($v) || is_object($v)) return null;
            $v = trim((string) $v);
            return $v === '' ? null : Str::limit($v, 255, '');
        };

        $email = fn ($key) => ($v = $text($key)) && filter_var($v, FILTER_VALIDATE_EMAIL) ? Str::lower($v) : null;

        $date = function ($key) use ($text) {
            $v = $text($key);
            if (!$v) return null;
            try {
                return Carbon::parse($v)->format('Y-m-d');
            } catch (\Throwable $e) {
                return null;
            }
        };

        $choice = function ($key, array $map) use ($text) {
            $v = $text($key);
            if (!$v) return null;
            $k = Str::lower(preg_replace('/[\s\-]+/', '_', $v));
            return $map[$k] ?? null;
        };

        $program = null;
        if ($p = $text('program')) {
            $program = $programIndex[Str::lower($p)] ?? null;
        }

        return [
            'first_name' => $text('first_name'),
            'last_name' => $text('last_name'),
            'registration_number' => $text('registration_number'),
            'college_exam_number' => $text('college_exam_number'),
            'email' => $email('email'),
            'phone' => $text('phone'),
            'gender' => $choice('gender', ['male' => 'male', 'm' => 'male', 'female' => 'female', 'f' => 'female', 'other' => 'other']),
            'date_of_birth' => $date('date_of_birth'),
            'national_id' => $text('national_id'),
            'national_id_type' => $choice('national_id_type', [
                'national_id' => 'national_id', 'nida' => 'national_id', 'id' => 'national_id',
                'passport' => 'passport',
                'birth_certificate' => 'birth_certificate',
            ]),
            'address' => $text('address'),
            'city' => $text('city'),
            'country' => $text('country'),
            'program_id' => $program?->id,
            'program_name' => $program?->name,
            'department' => $program?->department?->name,
            'intake' => $text('intake'),
            'study_mode' => $choice('study_mode', [
                'full_time' => 'full_time', 'fulltime' => 'full_time',
                'part_time' => 'part_time', 'parttime' => 'part_time',
                'distance_learning' => 'distance_learning', 'distance' => 'distance_learning',
            ]),
            'guardian_name' => $text('guardian_name'),
            'guardian_phone' => $text('guardian_phone'),
            'guardian_email' => $email('guardian_email'),
            'guardian_relationship' => $text('guardian_relationship'),
            'guardian_address' => $text('guardian_address'),
        ] + $this->importedLevel($text('current_year'), $text('current_semester'));
    }

    /** Optional year / semester columns. Only valid values are returned so the column defaults (1 / 1) apply otherwise. */
    private function importedLevel(?string $year, ?string $semester): array
    {
        $out = [];

        if ($year !== null && preg_match('/\d+/', $year, $m) && (int) $m[0] >= 1 && (int) $m[0] <= 10) {
            $out['current_year'] = (int) $m[0];
        }

        if ($semester !== null) {
            $s = Str::lower(trim($semester));
            if (in_array($s, ['2', 'ii', 'second', 'semester 2', 'semester ii', 'sem 2', 'sem ii'], true)) {
                $out['current_semester'] = 2;
            } elseif (in_array($s, ['1', 'i', 'first', 'semester 1', 'semester i', 'sem 1', 'sem i'], true)) {
                $out['current_semester'] = 1;
            }
        }

        return $out;
    }
}
