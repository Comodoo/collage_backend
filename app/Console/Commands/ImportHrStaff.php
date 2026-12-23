<?php

namespace App\Console\Commands;

use App\Services\HrStaffImporter;
use Illuminate\Console\Command;

/**
 * Loads a staff list into HR profiles from a JSON file (kept out of git: it holds
 * real people's names and phone numbers). The HR page can import Excel too; this is
 * the command-line way to do the same thing.
 *
 *   php artisan hr:import-staff path/to/staff.json            # preview
 *   php artisan hr:import-staff path/to/staff.json --commit   # save
 *
 * Each entry uses the same keys as the spreadsheet import (full_name or first_name +
 * last_name, position_title, unit, employment_type, phone, ...). Someone already
 * present (same name and phone) is skipped, so running it twice is safe.
 */
class ImportHrStaff extends Command
{
    protected $signature = 'hr:import-staff {file : JSON file} {--commit : Save instead of previewing}';

    protected $description = 'Import staff (HR profiles without a login account) from a JSON file';

    public function handle(HrStaffImporter $importer): int
    {
        $rows = json_decode((string) @file_get_contents($this->argument('file')), true);
        if (!is_array($rows)) {
            $this->error('Could not read a JSON list from that file.');
            return self::FAILURE;
        }

        $result = $importer->import($rows, (bool) $this->option('commit'));

        foreach ($result['rows'] as $row) {
            if ($row['status'] === 'skipped') {
                $this->warn("Row {$row['row']} ({$row['name']}): {$row['reason']}");
            }
        }

        $this->info(($result['dry_run'] ? 'Would import' : 'Imported') . " {$result['created']}, skipped {$result['skipped']}.");
        if ($result['dry_run']) {
            $this->line('Run again with --commit to save.');
        }

        return self::SUCCESS;
    }
}
