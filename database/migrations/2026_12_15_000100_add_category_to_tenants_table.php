<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `tenants.category`: normal | courtesy (App\Enums\Customer\CustomerCategory).
 *
 * Workspaces on a plan granted by hand today are the courtesy ones, so they
 * are marked here. From now on the category is an admin's choice: it does not
 * follow the subscription.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('category', 20)->default('normal')->index();
        });

        DB::table('tenants')
            ->whereIn('current_subscription_id', DB::table('subscriptions')->where('status', 'manual')->select('id'))
            ->update(['category' => 'courtesy']);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn('category');
        });
    }
};
