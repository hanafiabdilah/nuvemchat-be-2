<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * `prospecting.use` runs searches and reads what they found. Importing a
 * prospect also needs `companies.manage` and `customers.update`, because that
 * is what it creates.
 *
 * Owner only: every search spends credits. Declared in RoleAndPermissionSeeder
 * too, but deploys only run `migrate --force`.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['prospecting.use'];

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
