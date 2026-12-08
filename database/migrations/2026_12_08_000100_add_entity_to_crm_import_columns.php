<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leads are imported too, and a column means something different there:
 * "Nome" is the customer's name in one file and the business in the other.
 * What a workspace did with a column is now remembered per kind of record;
 * the choices made so far were all customer imports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->string('entity', 20)->default('customer')->after('tenant_id');
        });

        // The new index first: it starts with tenant_id, so the tenant foreign
        // key keeps an index when the old one goes.
        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->unique(['tenant_id', 'entity', 'header'], 'crm_import_columns_entity_header_unique');
        });

        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'header']);
        });
    }

    public function down(): void
    {
        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->unique(['tenant_id', 'header']);
        });

        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->dropUnique('crm_import_columns_entity_header_unique');
            $table->dropColumn('entity');
        });
    }
};
