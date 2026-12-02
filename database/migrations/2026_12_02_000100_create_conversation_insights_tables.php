<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI reports on conversations (App\Services\Insights).
 *
 * Every resolved conversation is read once by an AI analyst and summed up in
 * `conversation_insights`; the reports are SQL over those rows plus the figures
 * the database already holds (sales, response times). The AI never counts
 * anything a query can count.
 *
 * - `insight_settings`: one row per workspace — whether it is on, which AI key
 *   and model the analyst runs on, the hub agent that carries them, and what
 *   the business sells (without it, "a lost sale" means nothing).
 *   Deliberately not an `ai_hub_agents` row: that table is the AI Agents page,
 *   where the analyst's prompt could be edited away or picked in a flow.
 * - `conversation_insights`: one row per conversation, rewritten when a
 *   reopened thread is resolved again.
 * - `conversation_insight_agents`: one row per attendant who wrote in that
 *   conversation, so "how is Ana doing" is a GROUP BY, not a JSON scan.
 * - `contact_insights`: the customer's profile, merged from every analysed
 *   conversation, kept on the contact because it outlives the thread.
 * - `insight_reports`: summaries a person asked the AI to write, so a report
 *   can be opened again without paying for it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insight_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // When it was last switched on. Nothing resolved before it is
            // read: analysing a workspace's past is a paid decision nobody
            // made by turning a switch on.
            $table->timestamp('enabled_at')->nullable();
            $table->foreignId('ai_hub_provider_credential_id')->nullable()
                ->constrained('ai_hub_provider_credentials')->nullOnDelete();
            $table->string('model', 100)->nullable();
            $table->string('hub_agent_id')->nullable();
            $table->string('agent_external_id')->nullable();
            $table->string('agent_hash', 64)->nullable();
            $table->text('business_description')->nullable();
            $table->unsignedBigInteger('average_ticket_cents')->nullable();
            $table->text('sale_definition')->nullable();
            $table->text('service_standards')->nullable();
            $table->timestamps();
        });

        Schema::create('conversation_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('connection_id')->nullable()->index();
            $table->unsignedBigInteger('contact_id')->nullable()->index();
            // done | failed
            $table->string('status', 20);
            // The last message the analysis read: a thread reopened and
            // resolved again with nothing new is not paid for twice.
            $table->unsignedBigInteger('analyzed_up_to_message_id')->nullable();
            $table->string('intent', 20)->nullable();
            $table->string('outcome', 20)->nullable();
            // ai | ledger — "won" read off the sales table beats the model's guess.
            $table->string('outcome_source', 10)->nullable();
            $table->string('lost_reason', 40)->nullable();
            $table->string('lost_reason_detail', 500)->nullable();
            $table->unsignedBigInteger('estimated_value_cents')->nullable();
            $table->unsignedBigInteger('recorded_sales_cents')->nullable();
            $table->string('currency', 3)->nullable();
            $table->text('summary')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('hub_run_id')->nullable();
            $table->string('model', 100)->nullable();
            $table->decimal('cost_usd', 14, 8)->nullable();
            // When the conversation closed: the report's period is about when
            // threads ended, which is also when they were read.
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'resolved_at'], 'ci_tenant_resolved_index');
            $table->index(['tenant_id', 'outcome'], 'ci_tenant_outcome_index');
        });

        Schema::create('conversation_insight_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_insight_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('messages_count')->default(0);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('strengths')->nullable();
            $table->json('improvements')->nullable();
            $table->json('evidence')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            // ⚠️ Named by hand: Laravel's generated names for these pass
            // MySQL's 64-character limit, which SQLite (the test suite) does
            // not enforce — the first deploy failed on exactly this.
            $table->unique(['conversation_insight_id', 'user_id'], 'cia_insight_user_unique');
            $table->index(['tenant_id', 'user_id', 'resolved_at'], 'cia_tenant_user_resolved_index');
        });

        Schema::create('contact_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('profile')->nullable();
            $table->unsignedInteger('conversations_analyzed')->default(0);
            $table->unsignedBigInteger('last_conversation_id')->nullable();
            $table->timestamps();
        });

        Schema::create('insight_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->json('filters')->nullable();
            $table->string('locale', 10)->nullable();
            $table->json('content');
            $table->string('hub_run_id')->nullable();
            $table->decimal('cost_usd', 14, 8)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insight_reports');
        Schema::dropIfExists('contact_insights');
        Schema::dropIfExists('conversation_insight_agents');
        Schema::dropIfExists('conversation_insights');
        Schema::dropIfExists('insight_settings');
    }
};
