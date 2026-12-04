<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a workspace did with each spreadsheet column it imported, by the
 * column's name: the field it went to, or nothing when it was left out. The
 * next file with a column of the same name is mapped the same way
 * (App\Services\Crm\ImportMemory).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_import_columns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // The header as the importer compares it: accents, case and
            // punctuation removed.
            $table->string('header', 191);
            // A field (`phone`, `custom.shoe_size`), or empty for "left out".
            $table->string('field', 80)->default('');
            $table->timestamps();

            $table->unique(['tenant_id', 'header']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_import_columns');
    }
};
