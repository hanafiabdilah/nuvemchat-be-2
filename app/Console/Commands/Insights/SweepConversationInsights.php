<?php

namespace App\Console\Commands\Insights;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status;
use App\Enums\Conversation\Type;
use App\Jobs\AnalyzeConversationInsight;
use App\Models\InsightSetting;
use App\Services\Insights\InsightAuditService;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The safety net under the observer for the AI reports.
 *
 * A resolved conversation is queued for analysis by ConversationObserver, but
 * not every resolution goes through a model save (bulk updates, a worker that
 * died, a balance that was empty at the time). This finds the recently
 * resolved conversations of every workspace with the reports on that were
 * never read, and queues them.
 *
 * Only the last two days, on purpose: the reports analyse what happens from
 * the moment they are switched on, never the history — reading a workspace's
 * past is a paid decision nobody made by turning a switch on.
 */
class SweepConversationInsights extends Command
{
    protected $signature = 'insights:sweep {--hours=48 : How far back to look} {--limit=300 : Most conversations queued per workspace per run}';

    protected $description = 'Queue the AI-report analysis of recently resolved conversations that were never read';

    public function handle(InsightAuditService $audits): int
    {
        Heartbeat::ping('insights:sweep');

        // "Analisar agora" runs whose worker died mid-reading carry on.
        $audits->recoverStuck();

        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;

        InsightSetting::query()
            ->where('enabled', true)
            ->whereNotNull('ai_hub_provider_credential_id')
            ->whereNotNull('business_description')
            ->each(function (InsightSetting $setting) use ($since, $limit, &$queued) {
                // Never before the switch was turned on — see the class note.
                $from = $setting->enabled_at && $setting->enabled_at->greaterThan($since)
                    ? $setting->enabled_at
                    : $since;

                $ids = DB::table('conversations')
                    ->join('connections', 'connections.id', '=', 'conversations.connection_id')
                    ->leftJoin('conversation_insights', 'conversation_insights.conversation_id', '=', 'conversations.id')
                    ->where('connections.tenant_id', $setting->tenant_id)
                    ->where('connections.channel', '!=', Channel::Email->value)
                    ->where('conversations.type', Type::Private->value)
                    ->where('conversations.status', Status::Resolved->value)
                    ->where('conversations.resolved_at', '>=', $from)
                    ->whereNull('conversation_insights.id')
                    // A thread the customer never wrote in is never read;
                    // without this it would be queued again every run.
                    ->whereExists(fn ($q) => $q->select(DB::raw(1))
                        ->from('messages')
                        ->whereColumn('messages.conversation_id', 'conversations.id')
                        ->where('messages.sender_type', 'incoming'))
                    ->orderBy('conversations.resolved_at')
                    ->limit($limit)
                    ->pluck('conversations.id');

                foreach ($ids as $id) {
                    AnalyzeConversationInsight::dispatch((int) $id)->onQueue(config('insights.queue'));
                    $queued++;
                }
            });

        $this->info("Queued {$queued} conversation(s).");

        return self::SUCCESS;
    }
}
