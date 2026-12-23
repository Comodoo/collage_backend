<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff who have no system login (tutors, cleaners, security...) get an HR record
 * of their own: name, phone and unit live on the profile, and the login, department
 * and hire date become optional. Also records NACTVET / VETA lecturers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_profiles', function (Blueprint $table) {
            $table->string('first_name')->nullable()->after('user_id');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('phone', 50)->nullable()->after('last_name');
            $table->string('unit')->nullable()->after('department_id'); // free-text unit/section, e.g. "Clinical Medicine"
            $table->string('lecturer_accreditation', 20)->default('none')->after('employment_type'); // none | nactvet | veta | both
            $table->index('lecturer_accreditation');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE hr_profiles MODIFY user_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE hr_profiles MODIFY department_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE hr_profiles MODIFY date_of_employment DATE NULL');
            DB::statement("ALTER TABLE hr_profiles MODIFY employment_type VARCHAR(30) NOT NULL DEFAULT 'permanent'");
        }

        // Operations & Planning can see revenue and payments (view only).
        foreach (['fees.view', 'payments.view'] as $code) {
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permissionId && DB::table('roles')->where('id', 'OPERATIONS_PLANNER')->exists()) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => 'OPERATIONS_PLANNER', 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('hr_profiles', function (Blueprint $table) {
            $table->dropIndex(['lecturer_accreditation']);
            $table->dropColumn(['first_name', 'last_name', 'phone', 'unit', 'lecturer_accreditation']);
        });
    }
};
