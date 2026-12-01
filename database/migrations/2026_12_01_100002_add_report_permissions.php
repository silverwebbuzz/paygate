<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each admin report has its own permission (client request 2026-12-01).
 * Admin roles that could open Reports keep every report until someone
 * unticks one in Roles & Permissions.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'reports.branch_deposits', 'reports.partner_deposits', 'reports.branch_withdrawals', 'reports.partner_withdrawals',
        'reports.payins', 'reports.payouts', 'reports.partners', 'reports.branches', 'reports.pairs',
        'reports.commission', 'reports.balances', 'reports.settlements',
    ];

    public function up(): void
    {
        $roleIds = DB::table('roles')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->where('roles.user_type', 'admin')
            ->where('role_permissions.permission', 'reports.view')
            ->pluck('roles.id');

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(array_map(
                fn (string $permission) => ['role_id' => $roleId, 'permission' => $permission],
                self::PERMISSIONS,
            ));
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::PERMISSIONS)->delete();
    }
};
