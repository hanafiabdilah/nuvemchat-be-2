<?php

namespace App\Jobs;

use App\Services\Insights\InsightAuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One lane of an "Analisar agora" run: reads the next pending conversation and
 * hands the lane on (InsightAuditService::readNext). A run holds at most
 * `insights.parallel` of these at once.
 *
 * One try: a failure is recorded on the conversation by readNext itself, and
 * a retry would be a second paid reading of the same chat.
 */
class RunInsightAuditReadings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Up to two hub calls (a retry on an unreadable answer) of 120 s each. */
    public int $timeout = 280;

    public function __construct(public int $auditId) {}

    public function handle(InsightAuditService $audits): void
    {
        $audits->readNext($this->auditId);
    }
}
