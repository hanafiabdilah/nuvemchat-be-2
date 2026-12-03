<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Analisar agora": the customer picks a period and gets one written report
 * (lost sales, service mistakes by the AI agent and by people, response times,
 * what to change). Built on the per-conversation analysis that already exists.
 *
 * - conversation_insights grows the fields of the review: what the customer
 *   wanted, conversation type, the issues found, the follow-up to send, and the
 *   key a result is reused under (conversation + last message + prompt version
 *   + business and agent rules), so an unchanged conversation is never paid for
 *   twice.
 * - conversation_insight_issues: one row per mistake, each with the messages
 *   and the exact quote that prove it, and who caused it. A row per issue,
 *   because the report counts them by category, cause and severity.
 * - insight_audits + insight_audit_conversations: one run of "Analisar agora"
 *   and the conversations it read.
 *
 * ⚠️ Index names are written by hand: MySQL refuses names over 64 characters
 * and the SQLite test suite does not notice (the first deploy of these tables
 * failed on exactly that).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->text('customer_intent')->nullable()->after('intent');
            $table->string('conversation_type', 20)->nullable()->after('customer_intent');
            $table->string('value_source', 30)->nullable()->after('estimated_value_cents');
            $table->boolean('resolved')->nullable()->after('value_source');
            $table->boolean('customer_asked_for_human')->default(false)->after('resolved');
            $table->boolean('handoff_done')->default(false)->after('customer_asked_for_human');
            $table->text('suggested_follow_up')->nullable()->after('summary');
            $table->string('sentiment_at_end', 10)->nullable()->after('suggested_follow_up');
            $table->string('confidence', 10)->nullable()->after('sentiment_at_end');
            $table->unsignedSmallInteger('issues_dropped')->default(0)->after('confidence');
            $table->boolean('transcript_cut')->default(false)->after('issues_dropped');
            $table->string('cache_key', 64)->nullable()->after('transcript_cut');
            $table->unsignedInteger('input_tokens')->default(0)->after('cost_usd');
            $table->unsignedInteger('cached_input_tokens')->default(0)->after('input_tokens');
            $table->unsignedInteger('output_tokens')->default(0)->after('cached_input_tokens');

            $table->index('cache_key', 'ci_cache_key_index');
        });

        Schema::create('conversation_insight_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_insight_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id')->index('cii_conversation_index');
            $table->string('category', 40);
            $table->string('caused_by', 20);
            $table->string('severity', 10);
            $table->json('message_ids');
            $table->text('quote');
            $table->text('what_should_have_happened')->nullable();
            // Who, worked out by code from the cited messages — the model only
            // says "a human" or "the AI agent".
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('ai_hub_agent_id')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'category'], 'cii_tenant_category_index');
        });

        Schema::table('insight_settings', function (Blueprint $table) {
            // The workspace's AI agents' knowledge, copied onto the analyst so
            // it can check each answer against it. Hash = what was copied.
            $table->string('knowledge_hash', 64)->nullable()->after('agent_hash');
            $table->json('knowledge_ids')->nullable()->after('knowledge_hash');
        });

        Schema::create('insight_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // running | summarizing | done | failed | cancelled
            $table->string('status', 20);
            $table->timestamp('period_from');
            $table->timestamp('period_to');
            $table->string('timezone', 64);
            $table->json('filters')->nullable();
            $table->unsignedInteger('to_read')->default(0);
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('reused')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->json('metrics')->nullable();
            $table->json('totals')->nullable();
            $table->json('report')->nullable();
            $table->decimal('cost_usd', 14, 8)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'ia_tenant_created_index');
            $table->index(['tenant_id', 'status'], 'ia_tenant_status_index');
        });

        Schema::create('insight_audit_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insight_audit_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('conversation_insight_id')->nullable();
            // pending | done | reused | failed
            $table->string('status', 10);
            $table->string('error', 300)->nullable();
            $table->timestamps();

            $table->unique(['insight_audit_id', 'conversation_id'], 'iac_audit_conversation_unique');
            $table->index(['insight_audit_id', 'status'], 'iac_audit_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insight_audit_conversations');
        Schema::dropIfExists('insight_audits');
        Schema::dropIfExists('conversation_insight_issues');

        Schema::table('insight_settings', function (Blueprint $table) {
            $table->dropColumn(['knowledge_hash', 'knowledge_ids']);
        });

        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->dropIndex('ci_cache_key_index');
            $table->dropColumn([
                'customer_intent', 'conversation_type', 'value_source', 'resolved', 'customer_asked_for_human',
                'handoff_done', 'suggested_follow_up', 'sentiment_at_end', 'confidence', 'issues_dropped',
                'transcript_cut', 'cache_key', 'input_tokens', 'cached_input_tokens', 'output_tokens',
            ]);
        });
    }
};
