<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks where each student is in their programme (year + semester) and keeps
 * a history of every move, so promotions can be audited and corrected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->unsignedTinyInteger('current_year')->default(1)->after('intake');
            $table->unsignedTinyInteger('current_semester')->default(1)->after('current_year');
            $table->string('academic_year', 20)->nullable()->after('current_semester');
            $table->string('student_status', 20)->default('active')->after('academic_year'); // active|deferred|repeating|graduated|discontinued
        });

        Schema::create('student_progressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->constrained()->onDelete('cascade');
            $table->string('action', 20); // promote | graduate | set
            $table->unsignedTinyInteger('from_year');
            $table->unsignedTinyInteger('from_semester');
            $table->string('from_status', 20);
            $table->unsignedTinyInteger('to_year');
            $table->unsignedTinyInteger('to_semester');
            $table->string('to_status', 20);
            $table->string('academic_year', 20)->nullable();
            $table->boolean('override')->default(false); // moved although the pass rule was not met
            $table->unsignedSmallInteger('bills_created')->default(0);
            $table->string('reason')->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['registration_id', 'created_at']);
        });

        // New permission, granted to ADMIN and to roles that can already approve registrations.
        $code = 'registrations.progress';
        if (!DB::table('permissions')->where('code', $code)->exists()) {
            DB::table('permissions')->insert([
                'code' => $code,
                'module' => 'registrations',
                'action' => 'progress',
                'label' => 'Promote / manage student progression',
                'hint' => 'Registrations — move students between semesters and years',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $permissionId = DB::table('permissions')->where('code', $code)->value('id');
        $roleIds = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'registrations.approve')
            ->pluck('role_permissions.role_id')
            ->merge(DB::table('roles')->where('id', 'ADMIN')->pluck('id'))
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('code', 'registrations.progress')->delete();
        Schema::dropIfExists('student_progressions');
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['current_year', 'current_semester', 'academic_year', 'student_status']);
        });
    }
};
