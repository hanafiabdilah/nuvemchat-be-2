<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Back Office permission for the Pricing page: every per-use selling price
 * (AI markup and model list, virtual numbers, prospecting, campaign e-mail)
 * in one place. Declared in PlatformRbacSeeder as well;
 * deploys only run `migrate --force`, so without this the page ships invisible.
 *
 * These prices used to be edited under bo.settings.manage (Integrations),
 * bo.ai-tokens.manage and bo.credits.manage (AI Tokens). Every platform role
 * holding one of those gets the new permission, so moving the editors to their
 * own page takes nothing away from anyone who could change a price yesterday.
 */
return new class extends Migration
{
    private const PERMISSION = 'bo.pricing.manage';

    private const PREVIOUS = ['bo.settings.manage', 'bo.ai-tokens.manage', 'bo.credits.manage'];

    public function up(): void
    {
        Permission::updateOrCreate(
            ['name' => self::PERMISSION, 'guard_name' => 'web'],
            ['is_platform' => true],
        );

        Role::query()
            ->where('is_platform', true)
            ->where(fn ($query) => $query
                ->where('name', 'super-admin')
                ->orWhereHas('permissions', fn ($permissions) => $permissions->whereIn('name', self::PREVIOUS)))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo(self::PERMISSION));

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', self::PERMISSION)->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
