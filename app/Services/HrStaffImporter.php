<?php

namespace App\Services;

use App\Models\HrProfile;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns spreadsheet rows (staff list) into HR profiles. One place for the rules so the
 * upload preview (dry run), the real import and the artisan command all agree.
 *
 * A row may give `full_name` ("Dr. SAID MOHAMMED HEMED") or `first_name` + `last_name`.
 * Honorifics are removed (Dr. is kept as a qualification), a trailing "CO" becomes
 * "CO (Clinical Officer)", and ALL-CAPS names are tidied to Title Case.
 */
class HrStaffImporter
{
    public const MAX_ROWS = 1000;

    /** Words in the position that mark a teaching post (used only when the Lecturer column is empty). */
    private const TEACHING_POSTS = ['tutor', 'lecturer'];

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{created:int, skipped:int, dry_run:bool, rows:array<int, array<string, mixed>>}
     */
    public function import(array $rows, bool $commit, ?int $userId = null): array
    {
        $existing = HrProfile::withTrashed()->get()
            ->mapWithKeys(fn ($p) => [$this->identity($p->first_name, $p->last_name, $p->phone) => true])->all();
        $usedNumbers = HrProfile::withTrashed()->pluck('employee_number')->map(fn ($n) => Str::lower($n))->flip()->all();
        $last = HrProfile::withTrashed()->where('employee_number', 'like', 'ZMC-EMP-%')->orderByDesc('employee_number')->value('employee_number');
        $counter = $last ? (int) substr($last, 8) : 0;

        $report = [];
        $created = 0;

        DB::beginTransaction();
        try {
            foreach ($rows as $index => $raw) {
                $rowNo = (int) ($raw['_row'] ?? $index + 2);
                $r = $this->normalize($raw);

                if ($r['first_name'] === null) {
                    // Completely empty lines are not worth reporting.
                    if ($this->isBlank($raw)) {
                        continue;
                    }
                    $report[] = ['row' => $rowNo, 'status' => 'skipped', 'name' => '', 'reason' => 'No name'];
                    continue;
                }

                $name = trim($r['first_name'] . ' ' . $r['last_name']);
                $identity = $this->identity($r['first_name'], $r['last_name'], $r['phone']);

                if (isset($existing[$identity])) {
                    $report[] = ['row' => $rowNo, 'status' => 'skipped', 'name' => $name, 'reason' => 'Already in HR (same name and phone) or repeated in the file'];
                    continue;
                }

                $number = $r['employee_number'];
                if ($number !== null && isset($usedNumbers[Str::lower($number)])) {
                    $report[] = ['row' => $rowNo, 'status' => 'skipped', 'name' => $name, 'reason' => "Employee number {$number} is already used"];
                    continue;
                }
                if ($number === null) {
                    do {
                        $number = 'ZMC-EMP-' . str_pad((string) ++$counter, 4, '0', STR_PAD_LEFT);
                    } while (isset($usedNumbers[Str::lower($number)]));
                }

                $existing[$identity] = true;
                $usedNumbers[Str::lower($number)] = true;

                $data = [
                    'employee_number' => $number,
                    'first_name' => $r['first_name'],
                    'last_name' => $r['last_name'],
                    'phone' => $r['phone'],
                    'unit' => $r['unit'],
                    'position_title' => $r['position_title'],
                    'employment_type' => $r['employment_type'],
                    'lecturer_accreditation' => $r['lecturer_accreditation'],
                    'date_of_employment' => $r['date_of_employment'],
                    'qualification_summary' => $r['qualification_summary'],
                    'emergency_contact_name' => $r['emergency_contact_name'],
                    'emergency_contact_phone' => $r['emergency_contact_phone'],
                    'employment_status' => $r['employment_status'],
                    'notes' => $r['notes'],
                ];

                if ($commit) {
                    HrProfile::create($data + ['created_by' => $userId, 'updated_by' => $userId]);
                }
                $created++;

                $report[] = [
                    'row' => $rowNo,
                    'status' => 'new',
                    'name' => $name,
                    'employee_number' => $number,
                    'position_title' => $r['position_title'],
                    'unit' => $r['unit'],
                    'employment_type' => $r['employment_type'],
                    'phone' => $r['phone'],
                    'lecturer_accreditation' => $r['lecturer_accreditation'],
                    'lecturer_inferred' => $r['lecturer_inferred'],
                    'qualification_summary' => $r['qualification_summary'],
                ];
            }

            $commit ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'dry_run' => !$commit,
            'created' => $created,
            'skipped' => count(array_filter($report, fn ($x) => $x['status'] === 'skipped')),
            'rows' => $report,
        ];
    }

    /** One spreadsheet row -> clean HR columns. */
    public function normalize(array $raw): array
    {
        $text = function (string $key) use ($raw): ?string {
            $v = $raw[$key] ?? null;
            if (is_array($v) || is_object($v)) {
                return null;
            }
            $v = trim(str_replace(["\u{2019}", "\u{FFFD}"], ["'", "'"], (string) $v));
            // A lone dash means "nothing here" in the source lists.
            return ($v === '' || preg_match('/^[\x{2013}\x{2014}\-\s]+$/u', $v)) ? null : Str::limit($v, 255, '');
        };

        $qualification = [];
        $first = $text('first_name');
        $last = $text('last_name');

        if ($first === null && ($full = $text('full_name'))) {
            $full = preg_replace('/\s+/', ' ', $full);
            if (preg_match('/^(dr|prof|mr|mrs|ms|miss)\.?\s+/i', $full, $m)) {
                if (in_array(Str::lower($m[1]), ['dr', 'prof'], true)) {
                    $qualification[] = Str::title($m[1]) . '.';
                }
                $full = substr($full, strlen($m[0]));
            }
            if (preg_match('/\sCO$/', $full)) {
                $full = trim(substr($full, 0, -3));
                $qualification[] = 'CO (Clinical Officer)';
            }
            [$first, $last] = array_pad(explode(' ', $full, 2), 2, null);
        }

        // ALL-CAPS lists read badly everywhere else in the system.
        $tidy = fn (?string $v) => ($v !== null && $v === mb_strtoupper($v)) ? mb_convert_case(mb_strtolower($v), MB_CASE_TITLE) : $v;
        $first = $tidy($first);
        $last = $tidy($last);

        $position = $text('position_title') ?? 'Not specified';
        $unit = $text('unit');

        $type = Str::lower(preg_replace('/[\s\-]+/', '_', $text('employment_type') ?? ''));
        $type = match (true) {
            in_array($type, ['full_time', 'fulltime'], true) => 'full_time',
            in_array($type, ['part_time', 'parttime'], true) => 'part_time',
            in_array($type, HrProfile::EMPLOYMENT_TYPES, true) => $type,
            default => 'other',
        };

        [$lecturer, $inferred] = $this->lecturer($text('lecturer_accreditation'), $position, $unit);

        $date = null;
        if ($d = $text('date_of_employment')) {
            try {
                $date = Carbon::parse($d)->format('Y-m-d');
            } catch (\Throwable) {
            }
        }

        $status = Str::lower(preg_replace('/[\s\-]+/', '_', $text('employment_status') ?? ''));
        $status = in_array($status, ['active', 'on_leave', 'suspended', 'resigned', 'terminated', 'retired'], true) ? $status : 'active';

        $phone = $text('phone');
        $phone = ($phone !== null && preg_match('/\d/', $phone)) ? preg_replace('/[^\d+]/', '', $phone) : null;

        if ($extra = $text('qualification_summary')) {
            $qualification[] = $extra;
        }

        return [
            'employee_number' => $text('employee_number'),
            'first_name' => $first,
            'last_name' => $last,
            'phone' => $phone,
            'unit' => $unit,
            'position_title' => $position,
            'employment_type' => $type,
            'lecturer_accreditation' => $lecturer,
            'lecturer_inferred' => $inferred,
            'date_of_employment' => $date,
            'qualification_summary' => $qualification ? implode(', ', $qualification) : null,
            'emergency_contact_name' => $text('emergency_contact_name'),
            'emergency_contact_phone' => $text('emergency_contact_phone'),
            'employment_status' => $status,
            'notes' => $text('notes'),
        ];
    }

    /** @return array{0:string,1:bool} accreditation and whether it was inferred */
    private function lecturer(?string $given, string $position, ?string $unit): array
    {
        if ($given !== null) {
            $g = Str::lower($given);
            $nact = str_contains($g, 'nact');
            $veta = str_contains($g, 'veta') || str_contains($g, 'vta');
            return [match (true) {
                $nact && $veta, $g === 'both' => 'both',
                $nact => 'nactvet',
                $veta => 'veta',
                default => 'none',
            }, false];
        }

        $isTeaching = collect(self::TEACHING_POSTS)->contains(fn ($w) => str_contains(Str::lower($position), $w));
        if ($isTeaching && $unit !== null) {
            $u = Str::lower($unit);
            if (str_contains($u, 'veta') || str_contains($u, 'vta')) {
                return ['veta', true];
            }
            if (str_contains($u, 'pharmacy') || str_contains($u, 'clinical')) {
                return ['nactvet', true];
            }
        }

        return ['none', false];
    }

    private function isBlank(array $raw): bool
    {
        foreach ($raw as $k => $v) {
            if ($k !== '_row' && trim((string) (is_scalar($v) ? $v : '')) !== '') {
                return false;
            }
        }
        return true;
    }

    private function identity(?string $first, ?string $last, ?string $phone): string
    {
        return mb_strtolower(trim("{$first}|{$last}|" . preg_replace('/\D/', '', (string) $phone)));
    }
}
