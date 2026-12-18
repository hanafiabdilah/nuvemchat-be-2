<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An import column can feed more than one field ("Telefone" → phone and the
 * custom field "Telefone fixo"), so its memory is one row per field instead of
 * one row per column. With one row, the field written last won — always the
 * secondary one, because the built-in fields come first — and the next file
 * arrived with its name or phone column sent somewhere else.
 *
 * The new index first: it starts with tenant_id, so the tenant foreign key
 * keeps an index when the old one goes. Rows already stored stay valid (one
 * field each).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->unique(['tenant_id', 'entity', 'header', 'field'], 'crm_import_columns_header_field_unique');
        });

        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->dropUnique('crm_import_columns_entity_header_unique');
        });
    }

    public function down(): void
    {
        // Back to one field per column: keep the first row of each column.
        $keep = \Illuminate\Support\Facades\DB::table('crm_import_columns')
            ->selectRaw('MIN(id) as id')
            ->groupBy('tenant_id', 'entity', 'header')
            ->pluck('id');

        \Illuminate\Support\Facades\DB::table('crm_import_columns')->whereNotIn('id', $keep)->delete();

        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->unique(['tenant_id', 'entity', 'header'], 'crm_import_columns_entity_header_unique');
        });

        Schema::table('crm_import_columns', function (Blueprint $table) {
            $table->dropUnique('crm_import_columns_header_field_unique');
        });
    }
};
