<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamResult;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Registration;
use App\Models\StudentProgression;
use App\Services\TermBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moves students through their programme: semester 1 -> 2 -> next year ->
 * graduation. Runs per program (each program keeps its own year and calendar).
 * A student is eligible when every published result of the current term is a
 * pass; an admin can override that for individual students, or correct a
 * student's term / status directly.
 */
class ProgressionController extends Controller
{
    /** Minimum total score (out of 100) that counts as a pass. */
    public const PASS_MARK = 40;

    public const STATUSES = ['active', 'deferred', 'repeating', 'graduated', 'discontinued'];

    /** Students of one program at one term, with their eligibility. */
    public function index(Request $request)
    {
        $data = $request->validate([
            'program_id' => 'required|integer|exists:programs,id',
            'year' => 'nullable|integer|min:1|max:10',
            'semester' => 'nullable|integer|in:1,2',
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            'intake' => 'nullable|string|max:255',
        ]);

        if (!$request->user()->managesProgram($data['program_id'])) {
            return response()->json(['message' => 'This program is not in your department'], 403);
        }

        $program = Program::findOrFail($data['program_id']);

        $registrations = Registration::where('status', 'approved')
            ->whereNotNull('user_id')
            ->where('program_id', $program->id)
            ->when(isset($data['year']), fn ($q) => $q->where('current_year', $data['year']))
            ->when(isset($data['semester']), fn ($q) => $q->where('current_semester', $data['semester']))
            ->when(!empty($data['intake']), fn ($q) => $q->where('intake', $data['intake']))
            ->where('student_status', $data['status'] ?? 'active')
            ->orderBy('last_name')->orderBy('first_name')
            ->get();

        $results = $this->resultsFor($registrations);
        $balances = Payment::whereIn('registration_id', $registrations->pluck('id'))
            ->where('status', 'pending')
            ->groupBy('registration_id')
            ->selectRaw('registration_id, SUM(amount) as total')
            ->pluck('total', 'registration_id');

        $rows = $registrations->map(function (Registration $r) use ($results, $balances, $program) {
            $eligibility = $this->eligibility($r, $results->get($r->user_id, collect()));
            $next = $this->nextTerm($r->current_year, $r->current_semester, (int) $program->duration);

            return [
                'id' => $r->id,
                'name' => trim("{$r->first_name} {$r->last_name}"),
                'registration_number' => $r->registration_number,
                'current_year' => $r->current_year,
                'current_semester' => $r->current_semester,
                'academic_year' => $r->academic_year,
                'student_status' => $r->student_status,
                'intake' => $r->intake,
                'eligible' => $eligibility['eligible'],
                'reason' => $eligibility['reason'],
                'results_count' => $eligibility['count'],
                'failed_count' => $eligibility['failed'],
                'outstanding_balance' => (float) ($balances[$r->id] ?? 0),
                'next' => $next,
            ];
        })->values();

        return response()->json([
            'program' => ['id' => $program->id, 'name' => $program->name, 'duration' => (int) $program->duration],
            'intakes' => Registration::where('status', 'approved')->whereNotNull('user_id')
                ->where('program_id', $program->id)->whereNotNull('intake')->where('intake', '!=', '')
                ->distinct()->orderBy('intake')->pluck('intake')->values(),
            'pass_mark' => self::PASS_MARK,
            'students' => $rows,
        ]);
    }

    /**
     * Move students to their next term. Without `ids` every eligible student of
     * the given term moves; with `ids` only those do, and any that is not
     * eligible must also be listed in `override_ids`.
     */
    public function promote(Request $request)
    {
        $data = $request->validate([
            'program_id' => 'required|integer|exists:programs,id',
            'from_year' => 'required|integer|min:1|max:10',
            'from_semester' => 'required|integer|in:1,2',
            'academic_year' => 'required|string|max:20',
            'ids' => 'nullable|array',
            'ids.*' => 'integer',
            'override_ids' => 'nullable|array',
            'override_ids.*' => 'integer',
            'reason' => 'nullable|string|max:255',
            'intake' => 'nullable|string|max:255',
        ]);

        if (!$request->user()->managesProgram($data['program_id'])) {
            return response()->json(['message' => 'This program is not in your department'], 403);
        }

        $program = Program::findOrFail($data['program_id']);
        $duration = (int) $program->duration;
        $override = collect($data['override_ids'] ?? [])->map(fn ($v) => (int) $v);

        $scope = Registration::where('status', 'approved')
            ->whereNotNull('user_id')
            ->where('program_id', $program->id)
            ->where('current_year', $data['from_year'])
            ->where('current_semester', $data['from_semester'])
            ->where('student_status', 'active')
            ->when(!empty($data['intake']), fn ($q) => $q->where('intake', $data['intake']))
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->get();

        $results = $this->resultsFor($scope);
        $report = [];
        $moved = 0;
        $graduated = 0;

        // Ids that were asked for but are not in this term any more (already moved, wrong program...).
        foreach (collect($data['ids'] ?? [])->diff($scope->pluck('id')) as $missing) {
            $report[] = ['id' => (int) $missing, 'outcome' => 'skipped', 'message' => 'Not an active student of this program at that term.'];
        }

        foreach ($scope as $registration) {
            $check = $this->eligibility($registration, $results->get($registration->user_id, collect()));
            $forced = !$check['eligible'];

            if ($forced && !$override->contains($registration->id)) {
                $report[] = ['id' => $registration->id, 'outcome' => 'skipped', 'message' => $check['reason']];
                continue;
            }

            try {
                $outcome = DB::transaction(function () use ($registration, $data, $duration, $forced, $request) {
                    // Re-read under lock so a double submit cannot move the same student twice.
                    $locked = Registration::lockForUpdate()->find($registration->id);
                    if ((int) $locked->current_year !== (int) $data['from_year']
                        || (int) $locked->current_semester !== (int) $data['from_semester']
                        || $locked->student_status !== 'active') {
                        return ['outcome' => 'skipped', 'message' => 'Already moved.'];
                    }

                    $next = $this->nextTerm($locked->current_year, $locked->current_semester, $duration);
                    $from = $locked->only(['current_year', 'current_semester', 'student_status']);

                    if ($next === null) {
                        $locked->update(['student_status' => 'graduated', 'academic_year' => $data['academic_year']]);
                        $bills = 0;
                        $action = 'graduate';
                    } else {
                        $locked->update([
                            'current_year' => $next['year'],
                            'current_semester' => $next['semester'],
                            'academic_year' => $data['academic_year'],
                        ]);
                        $bills = TermBilling::generate($locked, $next['year'], $next['semester']);
                        $action = 'promote';
                    }

                    StudentProgression::create([
                        'registration_id' => $locked->id,
                        'action' => $action,
                        'from_year' => $from['current_year'],
                        'from_semester' => $from['current_semester'],
                        'from_status' => $from['student_status'],
                        'to_year' => $locked->current_year,
                        'to_semester' => $locked->current_semester,
                        'to_status' => $locked->student_status,
                        'academic_year' => $data['academic_year'],
                        'override' => $forced,
                        'bills_created' => $bills,
                        'reason' => $data['reason'] ?? null,
                        'performed_by' => $request->user()->id,
                    ]);

                    return ['outcome' => $action, 'bills' => $bills];
                });
            } catch (\Throwable $e) {
                report($e);
                $outcome = ['outcome' => 'error', 'message' => 'Could not move this student.'];
            }

            if ($outcome['outcome'] === 'promote') $moved++;
            if ($outcome['outcome'] === 'graduate') $graduated++;

            $report[] = ['id' => $registration->id] + $outcome;
        }

        return response()->json([
            'message' => "{$moved} promoted, {$graduated} graduated.",
            'moved' => $moved,
            'graduated' => $graduated,
            'results' => $report,
        ]);
    }

    /**
     * Admin correction: put students at an exact year / semester / status
     * (set the level of an imported cohort, hold someone back, defer, repeat,
     * undo a mistaken promotion). Does not generate bills.
     */
    public function set(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
            'year' => 'required|integer|min:1|max:10',
            'semester' => 'required|integer|in:1,2',
            'student_status' => 'required|in:' . implode(',', self::STATUSES),
            'academic_year' => 'nullable|string|max:20',
            'reason' => 'required|string|max:255',
        ]);

        $registrations = Registration::with('program')
            ->where('status', 'approved')->whereNotNull('user_id')
            ->whereIn('id', $data['ids'])
            ->when($request->user()->restrictedDepartmentIds() !== null, fn ($q) => $q->whereIn('program_id', \App\Models\Program::whereIn('department_id', $request->user()->restrictedDepartmentIds())->select('id')))
            ->get();

        $report = [];
        foreach (collect($data['ids'])->diff($registrations->pluck('id')) as $missing) {
            $report[] = ['id' => (int) $missing, 'outcome' => 'skipped', 'message' => 'Not a registered student.'];
        }

        $updated = 0;
        foreach ($registrations as $r) {
            $duration = (int) ($r->program?->duration ?? 0);
            if ($duration > 0 && $data['year'] > $duration) {
                $report[] = ['id' => $r->id, 'outcome' => 'skipped', 'message' => "Program lasts {$duration} year(s)."];
                continue;
            }

            DB::transaction(function () use ($r, $data, $request) {
                $from = $r->only(['current_year', 'current_semester', 'student_status']);
                $r->update([
                    'current_year' => $data['year'],
                    'current_semester' => $data['semester'],
                    'student_status' => $data['student_status'],
                    'academic_year' => $data['academic_year'] ?? $r->academic_year,
                ]);

                StudentProgression::create([
                    'registration_id' => $r->id,
                    'action' => 'set',
                    'from_year' => $from['current_year'],
                    'from_semester' => $from['current_semester'],
                    'from_status' => $from['student_status'],
                    'to_year' => $r->current_year,
                    'to_semester' => $r->current_semester,
                    'to_status' => $r->student_status,
                    'academic_year' => $r->academic_year,
                    'override' => true,
                    'reason' => $data['reason'],
                    'performed_by' => $request->user()->id,
                ]);
            });

            $updated++;
            $report[] = ['id' => $r->id, 'outcome' => 'set'];
        }

        return response()->json(['message' => "{$updated} student(s) updated.", 'updated' => $updated, 'results' => $report]);
    }

    /** Movement history for one student, newest first. */
    public function history(Request $request)
    {
        $request->validate(['registration_id' => 'required|integer']);

        $owner = Registration::find($request->registration_id);
        if ($owner && !$request->user()->managesProgram($owner->program_id)) {
            return response()->json(['message' => 'This student is not in your department'], 403);
        }

        $rows = StudentProgression::with('performer')
            ->where('registration_id', $request->registration_id)
            ->latest('id')->limit(100)->get();

        return response()->json($rows);
    }

    /** Next term after (year, semester), or null when that was the last one. */
    private function nextTerm(int $year, int $semester, int $duration): ?array
    {
        if ($semester === 1) {
            return ['year' => $year, 'semester' => 2];
        }

        return $year < $duration ? ['year' => $year + 1, 'semester' => 1] : null;
    }

    /** Published results per student user id, with the offering loaded. */
    private function resultsFor(Collection $registrations): Collection
    {
        if ($registrations->isEmpty()) {
            return collect();
        }

        return ExamResult::with('courseOffering:id,semester,academic_year')
            ->where('status', ExamResult::STATUS_PUBLISHED)
            ->whereIn('student_id', $registrations->pluck('user_id'))
            ->get()
            ->groupBy('student_id');
    }

    /** Pass rule: at least one published result for the current term and none below the pass mark. */
    private function eligibility(Registration $r, Collection $studentResults): array
    {
        if ($r->student_status !== 'active') {
            return ['eligible' => false, 'reason' => 'Status is ' . $r->student_status . '.', 'count' => 0, 'failed' => 0];
        }

        $semester = $r->current_semester === 1 ? 'first' : 'second';
        $term = $studentResults->filter(function ($result) use ($semester, $r) {
            $offering = $result->courseOffering;
            return $offering
                && $offering->semester === $semester
                && (blank($r->academic_year) || $offering->academic_year === $r->academic_year);
        });

        $failed = $term->filter(fn ($res) => (float) $res->total_score < self::PASS_MARK)->count();

        if ($term->isEmpty()) {
            return ['eligible' => false, 'reason' => 'No published results for this term.', 'count' => 0, 'failed' => 0];
        }
        if ($failed > 0) {
            return ['eligible' => false, 'reason' => "Failed {$failed} of {$term->count()} course(s).", 'count' => $term->count(), 'failed' => $failed];
        }

        return ['eligible' => true, 'reason' => null, 'count' => $term->count(), 'failed' => 0];
    }
}
