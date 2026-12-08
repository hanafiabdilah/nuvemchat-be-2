<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a contact's name came from, so the weaker source cannot overwrite the
 * stronger one. Null = the channel profile (WhatsApp push name, Instagram
 * name…), "phonebook" = the address book of the phone a connection runs on.
 * A name typed by a person is still `name_locked`, which outranks both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('name_source', 16)->nullable()->after('name_locked');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('name_source');
        });
    }
};
