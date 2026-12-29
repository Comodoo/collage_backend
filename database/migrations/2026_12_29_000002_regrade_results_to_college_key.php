<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regrades stored results to the college key: A 80-100, B 65-79, C 50-64, D 40-49, F 0-39
 * on a 4.0 scale. Totals are unchanged; only the grade letter and grade points move.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            UPDATE exam_results SET
              grade = CASE WHEN total_score >= 80 THEN 'A' WHEN total_score >= 65 THEN 'B' WHEN total_score >= 50 THEN 'C' WHEN total_score >= 40 THEN 'D' ELSE 'F' END,
              gpa_points = CASE WHEN total_score >= 80 THEN 4 WHEN total_score >= 65 THEN 3 WHEN total_score >= 50 THEN 2 WHEN total_score >= 40 THEN 1 ELSE 0 END
            WHERE total_score IS NOT NULL
        ");
    }

    public function down(): void
    {
        // Previous letters (B+, E) cannot be restored exactly; the old key was A>=70, B+>=60, B>=50, C>=40, D>=35.
    }
};
