<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepares registrations for bulk import:
 *  - a `draft` status for imported students awaiting admin review,
 *  - nearly every personal field becomes nullable, because spreadsheets are
 *    often incomplete and the admin completes them one by one,
 *  - the status set is reduced to draft / pending / approved / rejected.
 *    `payment_completed` is dropped: payment progress already lives on the
 *    payments themselves, and the status never gated anything.
 *
 * Column changes use raw SQL (MySQL) so doctrine/dbal is not required.
 */
return new class extends Migration
{
    private const NULLABLE_COLUMNS = [
        'user_id' => 'BIGINT UNSIGNED',
        'date_of_birth' => 'DATE',
        'gender' => "ENUM('male','female','other')",
        'phone' => 'VARCHAR(255)',
        'email' => 'VARCHAR(255)',
        'address' => 'VARCHAR(255)',
        'city' => 'VARCHAR(255)',
        'country' => 'VARCHAR(255)',
        'national_id' => 'VARCHAR(255)',
        'national_id_type' => "ENUM('passport','national_id','birth_certificate')",
        'program_id' => 'BIGINT UNSIGNED',
        'program_name' => 'VARCHAR(255)',
        'department' => 'VARCHAR(255)',
        'intake' => 'VARCHAR(255)',
        'study_mode' => "ENUM('full_time','part_time','distance_learning')",
        'guardian_name' => 'VARCHAR(255)',
        'guardian_phone' => 'VARCHAR(255)',
        'guardian_email' => 'VARCHAR(255)',
        'guardian_relationship' => 'VARCHAR(255)',
        'guardian_address' => 'VARCHAR(255)',
        'submitted_at' => 'TIMESTAMP',
    ];

    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->string('import_batch')->nullable()->after('status')->index();
        });

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::table('registrations')->where('status', 'payment_completed')->update(['status' => 'pending']);

        foreach (self::NULLABLE_COLUMNS as $column => $type) {
            DB::statement("ALTER TABLE registrations MODIFY `{$column}` {$type} NULL DEFAULT NULL");
        }

        DB::statement("ALTER TABLE registrations MODIFY `status` ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('registrations')->where('status', 'draft')->update(['status' => 'pending']);
            DB::statement("ALTER TABLE registrations MODIFY `status` ENUM('pending','payment_completed','approved','rejected') NOT NULL DEFAULT 'pending'");
            // Column nullability is intentionally not reverted: rows may now hold nulls.
        }

        Schema::table('registrations', function (Blueprint $table) {
            $table->dropIndex(['import_batch']);
            $table->dropColumn('import_batch');
        });
    }
};
