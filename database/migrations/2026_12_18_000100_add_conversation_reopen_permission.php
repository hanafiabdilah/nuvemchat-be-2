<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * `conversations.reopen` — opening a resolved conversation again.
 *
 * Until now the Reopen button had no permission of its own: it followed the
 * connection's "return to the last agent" switch and its tolerance. That window
 * is gone from the button (a person reading the thread decides whether it is
 * the same visit), and this permission is what replaces the switch for a
 * workspace that wants closed conversations to stay closed.
 *
 * Handed to every workspace role and to every attendant who holds no role, the
 * same way the handover permissions were: a button that disappears from under
 * an agent mid-shift reads as a bug, not as a policy nobody chose. Declared in
 * RoleAndPermissionSeeder too, but deploys only run `migrate --force`.
 */
return new class extends Migration
{
    private const PERMISSION = 'conversations.reopen';

    public function up(): void
    {
        Permission::findOrCreate(self::PERMISSION, 'web');

        Role::query()
            ->where('guard_name', 'web')
            ->where('is_platform', false)
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo(self::PERMISSION));

        // Attendants who were given direct permissions instead of a role have
        // nothing above to inherit from.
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
