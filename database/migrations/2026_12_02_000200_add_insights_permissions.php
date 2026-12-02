<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * `insights.view` reads the AI reports — the per-attendant reviews, the lost
 * sales, and each customer's profile; `insights.manage` switches the analysis
 * on, chooses the AI key it is charged to and describes the business.
 *
 * Owner only. These reports judge the team's work and quote customers, so who
 * else may read them is the workspace's call. Declared in
 * RoleAndPermissionSeeder too, but deploys only run `migrate --force`.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'insights.view',
        'insights.manage',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::where('name', 'owner')->get()->each(
            fn (Role $role) => $role->givePermissionTo(self::PERMISSIONS)
        );

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::PERMISSIONS)->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
