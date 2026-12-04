<?php

namespace App\Jobs;

use App\Exceptions\Insights\InsightReadingException;
use App\Models\ConversationInsight;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Services\Insights\AuditReportWriter;
use App\Services\Insights\InsightAuditService;
use App\Services\Insights\InsightAuditTotals;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Stage 3 of an "Analisar agora" run: code adds everything up, one AI call
 * writes the report from those totals, and the run is closed with what it
 * really cost — the sum of what every reading done for it reported.
 *
 * A report call that fails does not lose the run: the figures, examples and
 * lists are all code's, so the report opens without the prose and says so.
 */
class FinishInsightAudit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** More than one only for "not now" from the provider (see handle()). */
    public int $tries = 3;

    /**
     * The report call is high effort with a large output, which the hub warns
     * can take several minutes (config insights.hub.report_timeout, 540 s).
     * ⚠️ The insights worker's --timeout must stay above this.
     */
    public int $timeout = 600;

    public function __construct(public int $auditId) {}

    public function handle(AuditReportWriter $writer, InsightAuditService $audits): void
    {
        $audit = InsightAudit::with('tenant')->find($this->auditId);

        // Running: every conversation was reused, the report is all that is left.
        if ($audit === null || ! in_array($audit->status, [InsightAudit::STATUS_RUNNING, InsightAudit::STATUS_SUMMARIZING], true)) {
            return;
        }

        $audit->update(['status' => InsightAudit::STATUS_SUMMARIZING, 'totals' => InsightAuditTotals::compute($audit)]);
        $audits->broadcast($audit);

        // Only readings done for this run are its cost; a reused one was paid
        // for earlier.
        $fresh = ConversationInsight::query()
            ->whereIn('id', InsightAuditConversation::where('insight_audit_id', $audit->id)
                ->where('status', InsightAuditConversation::DONE)
                ->pluck('conversation_insight_id'))
            ->get(['cost_usd', 'input_tokens', 'cached_input_tokens', 'output_tokens']);

        $cost = (float) $fresh->sum('cost_usd');
        $input = (int) $fresh->sum('input_tokens');
        $cached = (int) $fresh->sum('cached_input_tokens');
        $output = (int) $fresh->sum('output_tokens');
        $report = null;
        $error = null;

        if (($audit->totals['read'] ?? 0) > 0) {
            try {
                $written = $writer->write($audit);
                $report = $written['report'];
                $cost += (float) ($written['run']['cost_usd'] ?? 0);
                $input += (int) ($written['run']['input_tokens'] ?? 0);
                $cached += (int) ($written['run']['cached_input_tokens'] ?? 0);
                $output += (int) ($written['run']['output_tokens'] ?? 0);
            } catch (InsightReadingException $e) {
                // "Not now" from the provider: the run waits in summarizing and
                // the report is asked for again on the provider's clock.
                if ($e->kind === InsightReadingException::RETRY && $this->attempts() < $this->tries) {
                    $this->release($e->retryAfter ?? 60);

                    return;
                }

                Log::warning('FinishInsightAudit: the report could not be written', [
                    'audit_id' => $audit->id,
                    'reason' => $e->reason,
                    'error' => $e->getMessage(),
                ]);

                $error = 'report_failed';
            } catch (\Throwable $e) {
                Log::warning('FinishInsightAudit: the report could not be written', [
                    'audit_id' => $audit->id,
                    'error' => $e->getMessage(),
                ]);

                $error = 'report_failed';
            }
        }

        $audit->refresh();

        // Cancelled while the report was being written: keep what was spent,
        // but do not reopen the run.
        $status = $audit->status === InsightAudit::STATUS_CANCELLED ? InsightAudit::STATUS_CANCELLED : InsightAudit::STATUS_DONE;

        $audit->update([
            'status' => $status,
            'report' => $report,
            'error' => $error,
            'cost_usd' => $cost,
            'input_tokens' => $input,
            'cached_input_tokens' => $cached,
            'output_tokens' => $output,
            'finished_at' => now(),
        ]);

        $audits->broadcast($audit);
    }
}
