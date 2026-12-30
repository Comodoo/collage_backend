<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A head of department sees the courses of their department, so the HOD role can view courses
 * (the API limits the list to the department they head).
 */
return new class extends Migration
{
    private const CODES = ['courses.view'];

    public function up(): void
    {
        if (!DB::table('roles')->where('id', 'HOD')->exists()) {
            return;
        }

        foreach (self::CODES as $code) {
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => 'HOD', 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('code', self::CODES)->pluck('id');
        DB::table('role_permissions')->where('role_id', 'HOD')->whereIn('permission_id', $ids)->delete();
    }
};
