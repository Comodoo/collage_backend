<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revenue & Payments works the same on the operations panel as on the accountant and admin panels,
 * so Operations & Planning can approve payments and manage fee structures too.
 */
return new class extends Migration
{
    private const CODES = ['payments.verify', 'fees.create', 'fees.update', 'fees.delete'];

    public function up(): void
    {
        if (!DB::table('roles')->where('id', 'OPERATIONS_PLANNER')->exists()) {
            return;
        }

        foreach (self::CODES as $code) {
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => 'OPERATIONS_PLANNER', 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('code', self::CODES)->pluck('id');
        DB::table('role_permissions')->where('role_id', 'OPERATIONS_PLANNER')->whereIn('permission_id', $ids)->delete();
    }
};
