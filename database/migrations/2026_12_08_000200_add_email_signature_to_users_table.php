<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each agent's own e-mail signature (HTML, cleaned by EmailHtml), placed under
 * every new mail they write and — unless they turn it off — under replies.
 * Per person, not per mailbox: the signature says who is writing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('email_signature')->nullable();
            $table->boolean('email_signature_in_replies')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_signature', 'email_signature_in_replies']);
        });
    }
};
