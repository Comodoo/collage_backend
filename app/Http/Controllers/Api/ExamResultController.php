<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CourseOffering;
use App\Models\ExamResult;
use Illuminate\Http\Request;

class ExamResultController extends Controller
{
    public function index(Request $request)
    {
        $query = ExamResult::with(['student', 'courseOffering.course', 'submitter', 'reviewer']);

        if ($request->has('student_id')) {
            $query->where('student_id', $request->student_id);
        }

        if ($request->has('course_offering_id')) {
            $query->where('course_offering_id', $request->course_offering_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->user()->isStudent()) {
            $query->where('student_id', $request->user()->id)
                ->where('status', ExamResult::STATUS_PUBLISHED);
        } elseif ($request->user()->isInstructor()) {
            // Instructors only see results they recorded.
            $query->where('recorded_by', $request->user()->id);
        }

        // Heads of department only see results of their own department's courses.
        if (($departmentIds = $request->user()->restrictedDepartmentIds()) !== null) {
            $query->whereHas('courseOffering.course', fn ($q) => $q->whereIn('department_id', $departmentIds));
        }

        $perPage = min((int) $request->input('per_page', 100), 500);

        return response()->json($query->orderBy('created_at', 'desc')->paginate($perPage));
    }

    public function store(Request $request)
    {
        if (!$request->user()->isInstructor() && !$request->user()->canAction('results', 'create')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'student_id' => 'required|exists:users,id',
            'course_offering_id' => 'required|exists:course_offerings,id',
            'cat1_score' => 'nullable|numeric|min:0|max:100',
            'cat2_score' => 'nullable|numeric|min:0|max:100',
            'assignment_score' => 'nullable|numeric|min:0|max:100',
            'final_exam_score' => 'required|numeric|min:0|max:100',
            'remarks' => 'nullable|string',
        ]);

        $cat1 = $validated['cat1_score'] ?? 0;
        $cat2 = $validated['cat2_score'] ?? 0;
        $assignment = $validated['assignment_score'] ?? 0;
        $final = $validated['final_exam_score'];

        // Weighted calculation: CAT1 (10%) + CAT2 (10%) + Assignment (10%) + Final (70%)
        $totalScore = ($cat1 * 0.1) + ($cat2 * 0.1) + ($assignment * 0.1) + ($final * 0.7);
        $gradeData = $this->calculateGrade($totalScore);

        $result = ExamResult::create([
            'student_id' => $validated['student_id'],
            'course_offering_id' => $validated['course_offering_id'],
            'cat1_score' => $cat1,
            'cat2_score' => $cat2,
            'assignment_score' => $assignment,
            'final_exam_score' => $final,
            'total_score' => $totalScore,
            'grade' => $gradeData['grade'],
            'gpa_points' => $gradeData['gpa'],
            'status' => ExamResult::STATUS_DRAFT,
            'remarks' => $validated['remarks'] ?? null,
            'recorded_by' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'Exam result recorded as draft',
            'result' => $result->load(['student', 'courseOffering.course']),
        ], 201);
    }

    /**
     * Rows for the upload spreadsheet: each active student paired with the courses of their program,
     * narrowed by department, program, course, student year and semester.
     */
    public function template(Request $request)
    {
        $data = $request->validate([
            'department_id' => 'nullable|integer',
            'program_id' => 'nullable|integer',
            'course_id' => 'nullable|integer',
            'year' => 'nullable|integer|min:1|max:10',
            'semester' => 'nullable|in:1,2',
        ]);

        $allowed = $request->user()->restrictedDepartmentIds();

        $courses = \App\Models\Course::with('department:id,name')->where('status', 'active')
            ->when(!empty($data['department_id']), fn ($q) => $q->where('department_id', $data['department_id']))
            ->when(!empty($data['program_id']), fn ($q) => $q->where('program_id', $data['program_id']))
            ->when(!empty($data['course_id']), fn ($q) => $q->where('id', $data['course_id']))
            ->when(!empty($data['semester']), fn ($q) => $q->where('semester', $data['semester']))
            ->when($allowed !== null, fn ($q) => $q->whereIn('department_id', $allowed))
            ->get()->groupBy('program_id');

        $students = \App\Models\Registration::where('status', 'approved')->whereNotNull('user_id')
            ->where('student_status', 'active')
            ->whereIn('program_id', $courses->keys())
            ->when(!empty($data['year']), fn ($q) => $q->where('current_year', $data['year']))
            ->orderBy('program_id')->orderBy('last_name')->orderBy('first_name')
            ->get();

        $rows = [];
        foreach ($students as $s) {
            foreach ($courses->get($s->program_id, collect()) as $c) {
                $rows[] = [
                    'registration_number' => $s->registration_number,
                    'student' => trim("{$s->first_name} {$s->last_name}"),
                    'program' => $s->program_name,
                    'year' => $s->current_year,
                    'course_code' => $c->code,
                    'course' => $c->name,
                    'semester' => $c->semester,
                ];
                if (count($rows) >= \App\Services\ExamResultImporter::MAX_ROWS) {
                    break 2;
                }
            }
        }

        return response()->json(['rows' => $rows, 'truncated' => count($rows) >= \App\Services\ExamResultImporter::MAX_ROWS]);
    }

    /**
     * Bulk upload by the exam office (any mix of students, courses, years and semesters).
     * dry_run = true only previews; otherwise valid rows are saved.
     */
    public function bulkImport(Request $request, \App\Services\ExamResultImporter $importer)
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:' . \App\Services\ExamResultImporter::MAX_ROWS],
            'rows.*' => ['array'],
            'dry_run' => ['sometimes', 'boolean'],
            'status' => ['nullable', 'in:draft,submitted,published'],
            'academic_year' => ['nullable', 'string', 'max:20'],
            'semester' => ['nullable', 'in:1,2'],
            'scope' => ['nullable', 'array'],
        ]);

        $status = $data['status'] ?? ExamResult::STATUS_DRAFT;
        if ($status === ExamResult::STATUS_PUBLISHED && !$request->user()->isAdmin() && !$request->user()->canAction('results', 'publish')) {
            return response()->json(['message' => 'You are not allowed to publish results'], 403);
        }

        $result = $importer->import(
            $data['rows'],
            ['status' => $status, 'academic_year' => $data['academic_year'] ?? null, 'semester' => $data['semester'] ?? null, 'scope' => $data['scope'] ?? []],
            !$request->boolean('dry_run'),
            $request->user()->id,
            $request->user()->restrictedDepartmentIds()
        );

        return response()->json($result + [
            'message' => $result['dry_run']
                ? 'Preview only: nothing was saved.'
                : "{$result['created']} results added, {$result['updated']} updated, {$result['skipped']} skipped.",
        ]);
    }

    /** Intakes and academic years that exist for a program, to fill the print filters. */
    public function broadsheetOptions(Request $request)
    {
        if ($request->user()->isInstructor() && !$request->user()->canAction('results', 'view')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $programId = (int) ($request->validate(['program_id' => 'nullable|integer'])['program_id'] ?? 0);

        $intakes = \App\Models\Registration::when($programId, fn ($q) => $q->where('program_id', $programId))->whereNotNull('user_id')
            ->whereNotNull('intake')->where('intake', '!=', '')->distinct()->orderBy('intake')->pluck('intake');

        $years = CourseOffering::when($programId, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('program_id', $programId)))
            ->distinct()->orderByDesc('academic_year')->pluck('academic_year');

        return response()->json(['intakes' => $intakes, 'academic_years' => $years]);
    }

    /**
     * Result sheets for printing: one sheet per program, one row per student, one column per course,
     * with the module performance summary. Filters: program (or all programs, optionally within a
     * department), intake, student year, semester, academic year, which score to show, and whether
     * unpublished results are included.
     */
    public function broadsheet(Request $request)
    {
        if ($request->user()->isInstructor() && !$request->user()->canAction('results', 'view')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'program_id' => 'nullable|integer|exists:programs,id',
            'department_id' => 'nullable|integer',
            'intake' => 'nullable|string|max:255',
            'year' => 'nullable|integer|min:1|max:10',
            'semester' => 'nullable|in:1,2',
            'academic_year' => 'nullable|string|max:20',
            'component' => 'nullable|in:cat1,cat2,assignment,final,total',
            'include' => 'nullable|in:published,all',
        ]);

        $allowed = $request->user()->restrictedDepartmentIds();

        $programs = \App\Models\Program::with('department')
            ->when(!empty($data['program_id']), fn ($q) => $q->where('id', $data['program_id']))
            ->when(!empty($data['department_id']), fn ($q) => $q->where('department_id', $data['department_id']))
            ->when($allowed !== null, fn ($q) => $q->whereIn('department_id', $allowed))
            ->orderBy('name')->get();

        if (!empty($data['program_id']) && $programs->isEmpty()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $sheets = [];
        foreach ($programs as $program) {
            $sheet = $this->buildSheet($program, $data);
            // When printing everything, programs without students are left out.
            if (empty($data['program_id']) && $sheet['sit_status']['total'] === 0) {
                continue;
            }
            $sheets[] = $sheet;
        }

        return response()->json(['sheets' => $sheets]);
    }

    private function buildSheet(\App\Models\Program $program, array $data): array
    {
        $component = $data['component'] ?? 'total';
        $column = ['cat1' => 'cat1_score', 'cat2' => 'cat2_score', 'assignment' => 'assignment_score', 'final' => 'final_exam_score', 'total' => 'total_score'][$component];
        $semester = $data['semester'] ?? null;
        $publishedOnly = ($data['include'] ?? 'published') === 'published';

        $students = \App\Models\Registration::where('status', 'approved')->whereNotNull('user_id')
            ->where('program_id', $program->id)
            ->when(!empty($data['intake']), fn ($q) => $q->where('intake', $data['intake']))
            ->when(!empty($data['year']), fn ($q) => $q->where('current_year', $data['year']))
            ->orderBy('last_name')->orderBy('first_name')->get();

        // Results are found through the students, so they show whatever the course is linked to.
        $base = ExamResult::with('courseOffering.course')
            ->whereIn('student_id', $students->pluck('user_id'))
            ->whereHas('courseOffering', function ($q) use ($data, $semester) {
                $q->when(!empty($data['academic_year']), fn ($o) => $o->where('academic_year', $data['academic_year']))
                    ->when($semester, fn ($o) => $o->where('semester', $semester === '1' ? 'first' : 'second'));
            });

        $hiddenUnpublished = $publishedOnly
            ? (clone $base)->where('status', '!=', ExamResult::STATUS_PUBLISHED)->count()
            : 0;

        $results = $publishedOnly
            ? (clone $base)->where('status', ExamResult::STATUS_PUBLISHED)->orderBy('created_at')->get()
            : $base->orderBy('created_at')->get();

        // Columns: the courses that have results in this selection.
        $courses = $results->map(fn ($r) => $r->courseOffering->course)->filter()->unique('id')->sortBy('code')->values();

        // student -> course -> value (a later result for the same course wins).
        $matrix = [];
        foreach ($results as $r) {
            $matrix[$r->student_id][$r->courseOffering->course_id] = $r->{$column};
        }

        $rows = [];
        $stats = [];
        foreach ($courses as $c) {
            $stats[$c->id] = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'F' => 0, 'sit' => 0];
        }

        foreach ($students as $i => $reg) {
            $scores = [];
            foreach ($courses as $c) {
                $value = $matrix[$reg->user_id][$c->id] ?? null;
                if ($value === null) {
                    $scores[$c->id] = null;
                    continue;
                }
                $value = round((float) $value, 1);
                $grade = $this->sheetGrade($value);
                $scores[$c->id] = ['score' => $value, 'grade' => $grade];
                $stats[$c->id][$grade]++;
                $stats[$c->id]['sit']++;
            }

            $rows[] = [
                'sn' => $i + 1,
                'name' => mb_strtoupper(trim("{$reg->first_name} {$reg->last_name}")),
                'registration_number' => $reg->registration_number,
                'exam_number' => $reg->college_exam_number,
                'gender' => $reg->gender,
                'scores' => $scores,
            ];
        }

        $modules = $courses->map(function ($c) use ($stats) {
            $st = $stats[$c->id];
            $pass = $st['A'] + $st['B'] + $st['C'] + $st['D'];

            return [
                'id' => $c->id, 'code' => $c->code, 'name' => $c->name,
                'sit' => $st['sit'], 'A' => $st['A'], 'B' => $st['B'], 'C' => $st['C'], 'D' => $st['D'], 'F' => $st['F'],
                'pass' => $pass, 'pass_pct' => $st['sit'] ? round($pass * 100 / $st['sit'], 1) : 0,
                'fail' => $st['F'], 'fail_pct' => $st['sit'] ? round($st['F'] * 100 / $st['sit'], 1) : 0,
            ];
        })->values();

        $totalSit = $modules->sum('sit');
        $totalPass = $modules->sum('pass');
        $gender = fn ($g) => str_starts_with(mb_strtolower(trim((string) $g)), 'f') ? 'f' : (str_starts_with(mb_strtolower(trim((string) $g)), 'm') ? 'm' : null);
        $counts = collect($rows)->countBy(fn ($r) => $gender($r['gender']) ?? 'x');

        return [
            'meta' => [
                'program' => $program->name,
                'department' => $program->department?->name,
                'intake' => $data['intake'] ?? null,
                'year' => $data['year'] ?? null,
                'semester' => $semester,
                'academic_year' => $data['academic_year'] ?? null,
                'component' => $component,
                'include' => $data['include'] ?? 'published',
            ],
            'courses' => $courses->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name])->values(),
            'rows' => $rows,
            'modules' => $modules,
            'sit_status' => [
                'male' => (int) ($counts['m'] ?? 0),
                'female' => (int) ($counts['f'] ?? 0),
                'unknown' => (int) ($counts['x'] ?? 0),
                'total' => count($rows),
            ],
            'overall' => [
                'pass_pct' => $totalSit ? round($totalPass * 100 / $totalSit, 1) : 0,
                'fail_pct' => $totalSit ? round(($totalSit - $totalPass) * 100 / $totalSit, 1) : 0,
            ],
            'hidden_unpublished' => $hiddenUnpublished,
        ];
    }

    /** Grading key printed on the result sheet: A 80-100, B 65-79, C 50-64, D 40-49, F 0-39. */
    private function sheetGrade(float $score): string
    {
        return ExamResult::calculateGrade($score)['grade'];
    }

    public function show(Request $request, $id)
    {
        $result = ExamResult::with(['student', 'courseOffering.course', 'recorder', 'submitter', 'reviewer'])->findOrFail($id);

        if (!$this->inDepartment($request->user(), $result)) {
            return response()->json(['message' => 'This result is not in your department'], 403);
        }

        if ($request->user()->isStudent()) {
            if ($result->student_id !== $request->user()->id || $result->status !== ExamResult::STATUS_PUBLISHED) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }
        } elseif ($request->user()->isInstructor()) {
            if ($result->recorded_by !== $request->user()->id && !$request->user()->canAction('results', 'view')) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }
        }

        return response()->json($result);
    }

    public function update(Request $request, $id)
    {
        $result = ExamResult::findOrFail($id);

        if (!$this->inDepartment($request->user(), $result)) {
            return response()->json(['message' => 'This result is not in your department'], 403);
        }

        if (!$this->canEdit($request->user(), $result)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'cat1_score' => 'nullable|numeric|min:0|max:100',
            'cat2_score' => 'nullable|numeric|min:0|max:100',
            'assignment_score' => 'nullable|numeric|min:0|max:100',
            'final_exam_score' => 'nullable|numeric|min:0|max:100',
            'remarks' => 'nullable|string',
        ]);

        // Recalculate if scores changed
        $scoresChanged = isset($validated['cat1_score']) || isset($validated['cat2_score'])
            || isset($validated['assignment_score']) || isset($validated['final_exam_score']);

        if ($scoresChanged) {
            $cat1 = $validated['cat1_score'] ?? $result->cat1_score ?? 0;
            $cat2 = $validated['cat2_score'] ?? $result->cat2_score ?? 0;
            $assignment = $validated['assignment_score'] ?? $result->assignment_score ?? 0;
            $final = $validated['final_exam_score'] ?? $result->final_exam_score;

            $totalScore = ($cat1 * 0.1) + ($cat2 * 0.1) + ($assignment * 0.1) + ($final * 0.7);
            $gradeData = $this->calculateGrade($totalScore);

            $validated['total_score'] = $totalScore;
            $validated['grade'] = $gradeData['grade'];
            $validated['gpa_points'] = $gradeData['gpa'];
        }

        // Editing a rejected result moves it back to draft for resubmission.
        if ($result->isRejected()) {
            $validated['status'] = ExamResult::STATUS_DRAFT;
            $validated['rejection_reason'] = null;
            $validated['submitted_by'] = null;
            $validated['submitted_at'] = null;
            $validated['reviewed_by'] = null;
            $validated['reviewed_at'] = null;
        }

        $result->update($validated);

        return response()->json([
            'message' => 'Exam result updated successfully',
            'result' => $result->load(['student', 'courseOffering.course', 'submitter', 'reviewer']),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $result = ExamResult::findOrFail($id);

        if (!$request->user()->isAdmin()) {
            if (!$request->user()->isInstructor() || $result->recorded_by !== $request->user()->id || !$result->canBeEdited()) {
                return response()->json(['message' => 'Only draft or rejected results can be deleted by the recording instructor'], 403);
            }
        }

        $result->delete();

        return response()->json(['message' => 'Exam result deleted successfully']);
    }

    /**
     * Instructor submits draft/rejected results for admin review. Students cannot see them yet.
     */
    public function submit(Request $request, $id)
    {
        $result = ExamResult::findOrFail($id);

        if (!$request->user()->isAdmin()) {
            if (!$request->user()->isInstructor() || $result->recorded_by !== $request->user()->id) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }
        }

        if (!$result->canBeEdited()) {
            return response()->json(['message' => 'Only draft or rejected results can be submitted'], 422);
        }

        $result->update([
            'status' => ExamResult::STATUS_SUBMITTED,
            'submitted_by' => $request->user()->id,
            'submitted_at' => now(),
            'rejection_reason' => null,
        ]);

        return response()->json([
            'message' => 'Exam result submitted for approval',
            'result' => $result->load(['student', 'courseOffering.course', 'submitter']),
        ]);
    }

    /**
     * Admin publishes a submitted result. Only then can students see it.
     */
    public function publish(Request $request, $id)
    {
        $result = ExamResult::findOrFail($id);

        if (!$this->inDepartment($request->user(), $result)) {
            return response()->json(['message' => 'This result is not in your department'], 403);
        }

        if (!$request->user()->isAdmin() && !$request->user()->canAction('results', 'publish')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($result->status !== ExamResult::STATUS_SUBMITTED && $result->status !== ExamResult::STATUS_DRAFT) {
            return response()->json(['message' => 'Only submitted results can be published'], 422);
        }

        $result->update([
            'status' => ExamResult::STATUS_PUBLISHED,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
            'published_at' => now(),
        ]);

        return response()->json([
            'message' => 'Exam result published. Students can now view it.',
            'result' => $result->load(['student', 'courseOffering.course', 'reviewer']),
        ]);
    }

    /**
     * Admin rejects a submitted result with a reason. It returns to the teacher for correction.
     */
    public function reject(Request $request, $id)
    {
        $result = ExamResult::findOrFail($id);

        if (!$this->inDepartment($request->user(), $result)) {
            return response()->json(['message' => 'This result is not in your department'], 403);
        }

        if (!$request->user()->isAdmin() && !$request->user()->canAction('results', 'reject')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if ($result->status !== ExamResult::STATUS_SUBMITTED) {
            return response()->json(['message' => 'Only submitted results can be rejected'], 422);
        }

        $result->update([
            'status' => ExamResult::STATUS_REJECTED,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => $validated['reason'],
            'published_at' => null,
        ]);

        return response()->json([
            'message' => 'Exam result rejected and returned to the teacher',
            'result' => $result->load(['student', 'courseOffering.course', 'reviewer']),
        ]);
    }

    public function getStudentResults(Request $request, $studentId = null)
    {
        $targetStudentId = $studentId ?? $request->user()->id;

        if ($studentId && !$request->user()->isStudent() && $request->user()->restrictedDepartmentIds() !== null) {
            $program = \App\Models\Registration::where('user_id', $studentId)->value('program_id');
            if (!$request->user()->managesProgram($program)) {
                return response()->json(['message' => 'This student is not in your department'], 403);
            }
        }

        if ($studentId && $request->user()->isStudent() && $studentId != $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $results = ExamResult::with('courseOffering.course')
            ->where('student_id', $targetStudentId)
            ->where('status', ExamResult::STATUS_PUBLISHED)
            ->orderBy('created_at', 'desc')
            ->get();

        $totalPoints = $results->sum('gpa_points');
        $gpa = $results->count() > 0 ? $totalPoints / $results->count() : 0;

        return response()->json([
            'results' => $results,
            'summary' => [
                'total_courses' => $results->count(),
                'gpa' => round($gpa, 2),
                'total_points' => $totalPoints,
            ],
        ]);
    }

    public function getCourseResults(Request $request, $courseOfferingId)
    {
        if (!$request->user()->isInstructor() && !$request->user()->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $offering = CourseOffering::with('course')->findOrFail($courseOfferingId);
        if (!$request->user()->managesDepartment($offering->course?->department_id)) {
            return response()->json(['message' => 'This course is not in your department'], 403);
        }

        $results = ExamResult::with('student')
            ->where('course_offering_id', $courseOfferingId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($results);
    }

    /** Heads of department only work with results of their own department's courses. */
    private function inDepartment($user, ExamResult $result): bool
    {
        return $user->managesDepartment($result->courseOffering?->course?->department_id);
    }

    private function canEdit($user, ExamResult $result): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (!$user->isInstructor() && !$user->canAction('results', 'update')) {
            return false;
        }

        // Teachers may only edit their own draft/rejected results.
        if ($result->recorded_by !== $user->id) {
            return false;
        }

        return $result->canBeEdited();
    }

    private function calculateGrade($score)
    {
        return ExamResult::calculateGrade((float) $score);
    }
}