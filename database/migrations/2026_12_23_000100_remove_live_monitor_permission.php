<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The Back Office Live tab is gone, and with it the only thing
     * `bo.live.view` opened. Left in place it would still be listed (and
     * grantable) in the platform role editor's data while gating nothing.
     * Deleting the permission also drops it from every role and admin that
     * held it.
     */
    private const PERMISSION = 'bo.live.view';

    public function up(): void
    {
        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::updateOrCreate(
            ['name' => self::PERMISSION, 'guard_name' => 'web'],
            ['is_platform' => true],
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
