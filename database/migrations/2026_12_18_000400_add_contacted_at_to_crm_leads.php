<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a lead was last marked Contacted — the list's "Last contact" column,
 * and what it sorts by. Written by LeadService whenever the status becomes
 * Contacted; leads from before this column are filled from their timeline by
 * `crm:backfill-lead-contacted-at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table) {
            $table->timestamp('contacted_at')->nullable()->after('status');
            $table->index(['tenant_id', 'contacted_at'], 'crm_leads_tenant_contacted_idx');
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table) {
            $table->dropIndex('crm_leads_tenant_contacted_idx');
            $table->dropColumn('contacted_at');
        });
    }
};
