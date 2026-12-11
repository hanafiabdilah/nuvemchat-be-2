<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a template's body was written: `editor` (the visual editor, every
 * template so far) or `html` (a document the person wrote or uploaded). The
 * composer reopens it in the same mode, and the two are cleaned by different
 * rules (EmailHtml::clean).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', function (Blueprint $table) {
            $table->string('format', 10)->default('editor')->after('subject');
        });
    }

    public function down(): void
    {
        Schema::table('email_templates', function (Blueprint $table) {
            $table->dropColumn('format');
        });
    }
};
