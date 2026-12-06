<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives fee management its own permissions, without re-running the role seeder
 * (which would reset customised built-in roles to their defaults).
 *
 * Roles that could manage fees through settings.update keep that ability, and
 * the Accountant role gains it.
 */
return new class extends Migration
{
    private const ACTIONS = [
        'create' => 'Create fee',
        'update' => 'Edit fee',
        'delete' => 'Delete fee',
    ];

    public function up(): void
    {
        $roleIds = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'settings.update')
            ->pluck('role_permissions.role_id')
            ->merge(DB::table('roles')->whereIn('id', ['ADMIN', 'ACCOUNTANT'])->pluck('id'))
            ->unique();

        foreach (self::ACTIONS as $action => $label) {
            $code = "fees.{$action}";

            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'module' => 'fees',
                    'action' => $action,
                    'label' => $label,
                    'hint' => "Fees — {$label}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $permissionId = DB::table('permissions')->where('code', $code)->value('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Pivot rows are removed by the cascading foreign key.
        DB::table('permissions')->whereIn('code', ['fees.create', 'fees.update', 'fees.delete'])->delete();
    }
};
