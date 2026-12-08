<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ready-made e-mails: a subject, an HTML body with per-person tokens, and
 * Gallery files to attach. `user_id` null = the workspace's (everyone uses,
 * `email-templates.manage` edits); set = one person's own.
 *
 * Attachments are Gallery asset ids, never copies: a template sent to five
 * hundred customers must not store its PDF five hundred times.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('subject', 255)->nullable();
            $table->mediumText('html');
            $table->json('attachments')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_templates');
    }
};
