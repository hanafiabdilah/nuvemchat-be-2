<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who on a connection sees its contacts (App\Enums\Connection\ContactVisibility).
 * Every connection starts as `team`, which is how contacts were shown before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->string('contact_visibility', 16)->default('team');
        });
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->dropColumn('contact_visibility');
        });
    }
};
