<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Payments menu (admin and operations panels) and the Revenue & Payments page are gated by
 * fees.view, but that permission was never created, so only wildcard holders could see them.
 * Create it and give it to every role that can already view payments or manage fees.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['code' => 'fees.view'],
            [
                'module' => 'fees',
                'action' => 'view',
                'label' => 'View fees & payments',
                'hint' => 'Fees — View fee structures, revenue and payments',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $permissionId = DB::table('permissions')->where('code', 'fees.view')->value('id');

        $roleIds = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('permissions.code', ['payments.view', 'fees.create', 'fees.update', 'fees.delete'])
            ->pluck('role_permissions.role_id')
            ->merge(DB::table('roles')->whereIn('id', ['ADMIN', 'ACCOUNTANT', 'OPERATIONS_PLANNER'])->pluck('id'))
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('code', 'fees.view')->delete();
    }
};
