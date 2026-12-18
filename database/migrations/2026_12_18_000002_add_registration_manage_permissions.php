<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds registrations.create / update / delete (bulk import, editing drafts,
 * deleting) without re-running the role seeder, which would reset customised
 * roles. Roles that can already approve registrations get them, plus ADMIN.
 */
return new class extends Migration
{
    private const ACTIONS = [
        'create' => 'Create / import registrations',
        'update' => 'Edit registration',
        'delete' => 'Delete registration',
    ];

    public function up(): void
    {
        $roleIds = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'registrations.approve')
            ->pluck('role_permissions.role_id')
            ->merge(DB::table('roles')->where('id', 'ADMIN')->pluck('id'))
            ->unique();

        foreach (self::ACTIONS as $action => $label) {
            $code = "registrations.{$action}";

            // Already declared in config/admin_permissions.php, so a seeded database has them.
            if (!DB::table('permissions')->where('code', $code)->exists()) {
                DB::table('permissions')->insert([
                    'code' => $code,
                    'module' => 'registrations',
                    'action' => $action,
                    'label' => $label,
                    'hint' => "Registrations — {$label}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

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
        DB::table('permissions')
            ->whereIn('code', ['registrations.create', 'registrations.update', 'registrations.delete'])
            ->delete();
    }
};
