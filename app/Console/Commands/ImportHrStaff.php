<?php

namespace App\Console\Commands;

use App\Models\HrProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads a staff list into HR profiles from a JSON file (kept out of git: it holds
 * real people's names and phone numbers).
 *
 *   php artisan hr:import-staff path/to/staff.json            # preview
 *   php artisan hr:import-staff path/to/staff.json --commit   # save
 *
 * Each entry: first_name, last_name, position_title, unit, employment_type,
 * phone, lecturer_accreditation, qualification_summary, notes (all optional
 * except first_name and position_title). Someone already present (same name and
 * phone) is skipped, so running it twice is safe.
 */
class ImportHrStaff extends Command
{
    protected $signature = 'hr:import-staff {file : JSON file} {--commit : Save instead of previewing}';

    protected $description = 'Import staff (HR profiles without a login account) from a JSON file';

    public function handle(): int
    {
        $rows = json_decode((string) @file_get_contents($this->argument('file')), true);
        if (!is_array($rows)) {
            $this->error('Could not read a JSON list from that file.');
            return self::FAILURE;
        }

        $existing = HrProfile::withTrashed()->get()->mapWithKeys(fn ($p) => [$this->key($p->first_name, $p->last_name, $p->phone) => true])->all();
        $last = HrProfile::withTrashed()->where('employee_number', 'like', 'ZMC-EMP-%')->orderByDesc('employee_number')->value('employee_number');
        $n = $last ? (int) substr($last, 8) : 0;

        $created = 0;
        $skipped = 0;

        DB::beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                $first = trim($row['first_name'] ?? '');
                if ($first === '' || trim($row['position_title'] ?? '') === '') {
                    $this->warn('Row ' . ($i + 1) . ': needs a first name and a position - skipped.');
                    $skipped++;
                    continue;
                }

                $key = $this->key($first, $row['last_name'] ?? '', $row['phone'] ?? '');
                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }
                $existing[$key] = true;

                HrProfile::create([
                    'employee_number' => 'ZMC-EMP-' . str_pad((string) ++$n, 4, '0', STR_PAD_LEFT),
                    'first_name' => $first,
                    'last_name' => $row['last_name'] ?? null,
                    'phone' => $row['phone'] ?? null,
                    'unit' => $row['unit'] ?? null,
                    'position_title' => $row['position_title'],
                    'employment_type' => $row['employment_type'] ?? 'other',
                    'lecturer_accreditation' => $row['lecturer_accreditation'] ?? 'none',
                    'qualification_summary' => $row['qualification_summary'] ?? null,
                    'notes' => $row['notes'] ?? null,
                    'employment_status' => 'active',
                ]);
                $created++;
            }

            $this->option('commit') ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info(($this->option('commit') ? 'Imported' : 'Would import') . " {$created}, skipped {$skipped}.");
        if (!$this->option('commit')) {
            $this->line('Run again with --commit to save.');
        }

        return self::SUCCESS;
    }

    private function key(?string $first, ?string $last, ?string $phone): string
    {
        return mb_strtolower(trim("{$first}|{$last}|" . preg_replace('/\D/', '', (string) $phone)));
    }
}
