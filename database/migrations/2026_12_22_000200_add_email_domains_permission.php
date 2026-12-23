<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * `email-domains.manage` for every owner. Deploys only run `migrate --force`,
 * so the seeder alone would leave existing workspaces without the Sender
 * domains page. Custom roles are left alone: registering the business's
 * domain is the owner's call to delegate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('email-domains.manage', 'web');

        Role::where('name', 'owner')->get()->each(
            fn (Role $role) => $role->givePermissionTo('email-domains.manage')
        );

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'email-domains.manage')->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
