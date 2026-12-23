<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-mail campaigns through Amazon SES.
 *
 * - `email_sending_domains`: a workspace's domain registered in the platform's
 *   SES account. Unique across the platform — SES has one identity per domain,
 *   and two workspaces sending as the same domain would share its reputation.
 * - `email_suppressions`: addresses nobody sends to again. `tenant_id` null is
 *   platform-wide (a hard bounce: the mailbox does not exist for anyone);
 *   a tenant row is that workspace's (a complaint or an unsubscribe — the
 *   person asked one business to stop, not every business).
 * - `email_usage_periods`: what each month's plan allowance has consumed.
 * - tenants: the prepaid e-mails left over from the last block bought, the
 *   attachment data left over from the last gigabyte bought, and the
 *   reputation pause.
 * - broadcasts / broadcast_recipients: route, provider id and what happened to
 *   each e-mail after it left (delivered, opened, clicked, bounced…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_sending_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->unique();
            // pending | verified | failed | temporary_failure (SES's own words)
            $table->string('status', 30)->default('pending');
            $table->json('dkim_tokens')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
        });

        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('address', 320);
            // hard_bounce | complaint | unsubscribe | manual
            $table->string('reason', 30);
            $table->foreignId('broadcast_id')->nullable()->constrained()->nullOnDelete();
            $table->string('detail', 500)->nullable();
            $table->timestamps();

            $table->index(['address', 'tenant_id']);
        });

        Schema::create('email_usage_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // YYYY-MM in the workspace's own timezone.
            $table->char('period', 7);
            $table->unsignedInteger('included_used')->default(0);
            $table->unsignedInteger('paid_used')->default(0);
            // Attachment bytes sent through SES this month (billed per GB).
            $table->unsignedBigInteger('attachment_bytes')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'period']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedInteger('email_prepaid_remaining')->default(0);
            $table->unsignedInteger('email_blocks_bought')->default(0);
            // Attachment data already paid for (bytes left in the last GB bought).
            $table->unsignedBigInteger('email_attachment_bytes_remaining')->default(0);
            $table->unsignedInteger('email_data_blocks_bought')->default(0);
            $table->timestamp('email_sending_paused_at')->nullable();
            $table->string('email_sending_paused_reason', 500)->nullable();
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            // ses | smtp — decided when the campaign is created and kept, so a
            // domain verified halfway through does not split one campaign's
            // numbers across two roads.
            $table->string('delivery_route', 10)->nullable();
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('opened_count')->default(0);
            $table->unsignedInteger('clicked_count')->default(0);
            $table->unsignedInteger('bounced_count')->default(0);
            $table->unsignedInteger('complained_count')->default(0);
            $table->unsignedInteger('unsubscribed_count')->default(0);
        });

        Schema::table('broadcast_recipients', function (Blueprint $table) {
            $table->string('provider_message_id', 100)->nullable();
            // included | paid — which allowance paid for this e-mail.
            $table->string('billing', 10)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('clicked_at')->nullable();
            $table->unsignedInteger('click_count')->default(0);
            $table->timestamp('bounced_at')->nullable();
            $table->string('bounce_type', 20)->nullable();
            $table->timestamp('complained_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();

            $table->index('provider_message_id', 'broadcast_recipients_provider_msg_idx');
        });
    }

    public function down(): void
    {
        Schema::table('broadcast_recipients', function (Blueprint $table) {
            $table->dropIndex('broadcast_recipients_provider_msg_idx');
            $table->dropColumn([
                'provider_message_id', 'billing', 'delivered_at', 'opened_at', 'open_count',
                'clicked_at', 'click_count', 'bounced_at', 'bounce_type', 'complained_at', 'unsubscribed_at',
            ]);
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn([
                'delivery_route', 'delivered_count', 'opened_count', 'clicked_count',
                'bounced_count', 'complained_count', 'unsubscribed_count',
            ]);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'email_prepaid_remaining', 'email_blocks_bought',
                'email_attachment_bytes_remaining', 'email_data_blocks_bought',
                'email_sending_paused_at', 'email_sending_paused_reason',
            ]);
        });

        Schema::dropIfExists('email_usage_periods');
        Schema::dropIfExists('email_suppressions');
        Schema::dropIfExists('email_sending_domains');
    }
};
