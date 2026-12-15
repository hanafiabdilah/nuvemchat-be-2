<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The follow-up of people who signed up and never activated a plan: whether
 * the platform wrote to them, who is talking to them, and how it went.
 *
 * Who IS a prospect is never stored — it is read from what the workspace did
 * (App\Services\Customers\Prospects), so a row here cannot disagree with it.
 *
 * Workspaces that exist today get a row with `auto_message` off: they show up
 * in the list, but turning the feature on must not write to all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prospect_recoveries', function (Blueprint $table) {
            $table->id();
            // One per workspace, which is also what makes the message once-only.
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('new')->index();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('note')->nullable();
            $table->boolean('auto_message')->default(true);
            $table->timestamp('messaged_at')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('tenants')->orderBy('id')->select('id')->chunk(500, fn ($tenants) => DB::table('prospect_recoveries')->insert(
            $tenants->map(fn ($tenant) => [
                'tenant_id' => $tenant->id,
                'status' => 'new',
                'auto_message' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_recoveries');
    }
};
