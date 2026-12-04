<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which analyst instructions a reading was made with — so the "Analisar agora"
 * estimate can be based on what readings under the current instructions
 * really cost, not on readings made the way they were made before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->string('prompt_version', 40)->nullable()->after('model');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->dropColumn('prompt_version');
        });
    }
};
