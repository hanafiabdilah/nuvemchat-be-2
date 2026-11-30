<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * `contacts.view-all` — seeing the contacts and CRM records of every
 * connection, not only your own connections' and the customers you are in
 * charge of (App\Services\Access\ContactAccess).
 *
 * Handed to every workspace role and to attendants without one, because on the
 * day this ships everybody already sees everything: nothing may disappear from
 * anyone's screen until their workspace decides it. Roles and attendants
 * created afterwards start without it, the same way they start without a
 * connection. Declared in RoleAndPermissionSeeder too, but deploys only run
 * `migrate --force`.
 */
return new class extends Migration
{
    private const PERMISSION = 'contacts.view-all';

    public function up(): void
    {
        Permission::findOrCreate(self::PERMISSION, 'web');

        Role::query()
            ->where('guard_name', 'web')
            ->where('is_platform', false)
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo(self::PERMISSION));

        User::query()
            ->whereNotNull('tenant_id')
            ->whereDoesntHave('roles')
            ->chunkById(200, fn ($users) => $users->each(
                fn (User $user) => $user->givePermissionTo(self::PERMISSION)
            ));

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', self::PERMISSION)->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
