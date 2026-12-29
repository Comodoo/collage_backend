<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\ExamResult;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;

/**
 * Bulk exam result upload. import($rows, $options, false) is a dry run that reports exactly what a
 * real upload would do; with commit = true the valid rows are saved (rows with errors are left out).
 *
 * Row keys: registration_number, course_code, academic_year, semester, cat1, cat2, assignment, final_exam, remarks.
 * Options: status (draft|submitted|published), academic_year and semester defaults, and an optional
 * scope (department_id, program_id, course_id, year, semester) that rows must stay inside.
 */
class ExamResultImporter
{
    public const MAX_ROWS = 5000;

    public function import(array $rows, array $options, bool $commit, int $userId, ?array $allowedDepartments = null): array
    {
        $scope = $options['scope'] ?? [];
        $status = $options['status'] ?? ExamResult::STATUS_DRAFT;

        $numbers = collect($rows)->map(fn ($r) => mb_strtolower(trim((string) ($r['registration_number'] ?? ''))))->filter()->unique()->values();
        $codes = collect($rows)->map(fn ($r) => mb_strtolower(trim((string) ($r['course_code'] ?? ''))))->filter()->unique()->values();

        $registrations = Registration::whereNotNull('user_id')
            ->whereIn(DB::raw('LOWER(registration_number)'), $numbers)->get()
            ->keyBy(fn ($r) => mb_strtolower($r->registration_number));
        $courses = Course::whereIn(DB::raw('LOWER(code)'), $codes)->get()->keyBy(fn ($c) => mb_strtolower($c->code));

        $seen = [];
        $out = [];
        $valid = [];

        foreach ($rows as $i => $row) {
            $errors = [];
            $number = trim((string) ($row['registration_number'] ?? ''));
            $code = trim((string) ($row['course_code'] ?? ''));
            $reg = $registrations->get(mb_strtolower($number));
            $course = $courses->get(mb_strtolower($code));

            if ($number === '' || !$reg) {
                $errors[] = 'Student not found (registration number)';
            }
            if ($code === '' || !$course) {
                $errors[] = 'Course not found (course code)';
            }

            $year = trim((string) ($row['academic_year'] ?? '')) ?: ($options['academic_year'] ?? '');
            if ($year === '') {
                $errors[] = 'Academic year is required';
            }

            $semester = $this->semester($row['semester'] ?? null)
                ?? $this->semester($options['semester'] ?? null)
                ?? ($course ? $this->semester($course->semester) : null);
            if (!$semester) {
                $errors[] = 'Semester must be 1 or 2';
            }

            $scores = [];
            foreach (['cat1' => 'CAT 1', 'cat2' => 'CAT 2', 'assignment' => 'Assignment', 'final_exam' => 'Final exam'] as $key => $label) {
                $raw = $row[$key] ?? null;
                if ($raw === null || $raw === '') {
                    if ($key === 'final_exam') {
                        $errors[] = 'Final exam score is required';
                    }
                    $scores[$key] = null;
                    continue;
                }
                if (!is_numeric($raw) || $raw < 0 || $raw > 100) {
                    $errors[] = "{$label} must be a number from 0 to 100";
                    $scores[$key] = null;
                    continue;
                }
                $scores[$key] = round((float) $raw, 2);
            }

            // Stay inside the department the user is allowed to manage and the scope picked on screen.
            if ($course && $allowedDepartments !== null && !in_array((int) $course->department_id, $allowedDepartments, true)) {
                $errors[] = 'Course is outside your department';
            }
            if ($course && !empty($scope['department_id']) && (int) $course->department_id !== (int) $scope['department_id']) {
                $errors[] = 'Course is outside the selected department';
            }
            if ($course && !empty($scope['program_id']) && (int) $course->program_id !== (int) $scope['program_id']) {
                $errors[] = 'Course is outside the selected program';
            }
            if ($course && !empty($scope['course_id']) && (int) $course->id !== (int) $scope['course_id']) {
                $errors[] = 'Course is not the selected course';
            }
            if ($reg && !empty($scope['year']) && (int) $reg->current_year !== (int) $scope['year']) {
                $errors[] = 'Student is not in the selected year';
            }
            if ($semester && !empty($scope['semester']) && (string) $semester !== (string) $scope['semester']) {
                $errors[] = 'Row is outside the selected semester';
            }

            $existing = null;
            if (!$errors) {
                $dupKey = "{$reg->user_id}|{$course->id}|{$year}|{$semester}";
                if (isset($seen[$dupKey])) {
                    $errors[] = 'Duplicate of row ' . $seen[$dupKey];
                } else {
                    $seen[$dupKey] = $i + 1;
                    $offering = CourseOffering::where('course_id', $course->id)
                        ->where('academic_year', $year)
                        ->where('semester', $semester === '1' ? 'first' : 'second')
                        ->first();
                    $existing = $offering
                        ? ExamResult::where('student_id', $reg->user_id)->where('course_offering_id', $offering->id)->first()
                        : null;
                }
            }

            $total = null;
            $grade = null;
            if (!$errors) {
                $total = round(
                    ($scores['cat1'] ?? 0) * ExamResult::WEIGHT_CAT1 + ($scores['cat2'] ?? 0) * ExamResult::WEIGHT_CAT2
                    + ($scores['assignment'] ?? 0) * ExamResult::WEIGHT_ASSIGNMENT + $scores['final_exam'] * ExamResult::WEIGHT_FINAL,
                    2
                );
                $grade = ExamResult::calculateGrade($total)['grade'];
            }

            $out[] = [
                'row' => $i + 1,
                'registration_number' => $number,
                'student' => $reg ? trim("{$reg->first_name} {$reg->last_name}") : null,
                'course_code' => $code,
                'course' => $course?->name,
                'academic_year' => $year,
                'semester' => $semester,
                'cat1' => $scores['cat1'], 'cat2' => $scores['cat2'],
                'assignment' => $scores['assignment'], 'final_exam' => $scores['final_exam'],
                'total' => $total,
                'grade' => $grade,
                'status' => $errors ? 'error' : ($existing ? 'update' : 'create'),
                'errors' => $errors,
            ];

            if (!$errors) {
                $valid[] = [
                    'reg' => $reg, 'course' => $course, 'year' => $year, 'semester' => $semester,
                    'scores' => $scores, 'remarks' => $row['remarks'] ?? null,
                ];
            }
        }

        $created = 0;
        $updated = 0;

        if ($commit && $valid) {
            DB::transaction(function () use ($valid, $status, $userId, &$created, &$updated) {
                foreach ($valid as $v) {
                    $offering = CourseOffering::firstOrCreate(
                        [
                            'course_id' => $v['course']->id,
                            'academic_year' => $v['year'],
                            'semester' => $v['semester'] === '1' ? 'first' : 'second',
                        ],
                        ['instructor_id' => $userId, 'max_students' => 50, 'status' => 'active']
                    );

                    $result = ExamResult::firstOrNew([
                        'student_id' => $v['reg']->user_id,
                        'course_offering_id' => $offering->id,
                    ]);
                    $isNew = !$result->exists;

                    $result->fill([
                        'cat1_score' => $v['scores']['cat1'] ?? 0,
                        'cat2_score' => $v['scores']['cat2'] ?? 0,
                        'assignment_score' => $v['scores']['assignment'] ?? 0,
                        'final_exam_score' => $v['scores']['final_exam'],
                        'remarks' => $v['remarks'] ?: $result->remarks,
                        'recorded_by' => $userId,
                        'status' => $status,
                        'rejection_reason' => null,
                        'submitted_by' => $status === ExamResult::STATUS_DRAFT ? null : $userId,
                        'submitted_at' => $status === ExamResult::STATUS_DRAFT ? null : now(),
                        'reviewed_by' => $status === ExamResult::STATUS_PUBLISHED ? $userId : null,
                        'reviewed_at' => $status === ExamResult::STATUS_PUBLISHED ? now() : null,
                        'published_at' => $status === ExamResult::STATUS_PUBLISHED ? now() : null,
                    ])->save();

                    $isNew ? $created++ : $updated++;
                }
            });
        }

        $counts = collect($out)->countBy('status');

        return [
            'dry_run' => !$commit,
            'rows' => $out,
            'summary' => [
                'total' => count($out),
                'create' => (int) ($counts['create'] ?? 0),
                'update' => (int) ($counts['update'] ?? 0),
                'error' => (int) ($counts['error'] ?? 0),
            ],
            'created' => $created,
            'updated' => $updated,
            'skipped' => (int) ($counts['error'] ?? 0),
        ];
    }

    private function semester($value): ?string
    {
        $v = mb_strtolower(trim((string) $value));

        return match (true) {
            in_array($v, ['1', 'first', 'semester 1', 'semester one', 'semester_one', 'i'], true) => '1',
            in_array($v, ['2', 'second', 'semester 2', 'semester two', 'semester_two', 'ii'], true) => '2',
            default => null,
        };
    }
}
