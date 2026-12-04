<?php

namespace App\Jobs;

use App\Enums\Prospecting\SearchStatus;
use App\Models\ProspectSearch;
use App\Services\Prospecting\ProspectingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads both sources and builds the list. One try: a second run would spend
 * the CNPJá credits again for the same answer.
 *
 * ⚠️ Timeout budget: CNPJá's pages stop at prospecting.cnpja.time_budget
 * (110 s) and Overture's DuckDB run at prospecting.overture.timeout (150 s) —
 * the worker's --timeout must stay above this job's. A crash refunds the
 * whole charge (failed()).
 */
class RunProspectSearch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 290;

    public function __construct(public int $searchId) {}

    public function handle(ProspectingService $service): void
    {
        $search = ProspectSearch::find($this->searchId);

        if (! $search || $search->status !== SearchStatus::Queued) {
            return;
        }

        $service->run($search);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Prospecting: search failed', ['search_id' => $this->searchId, 'error' => $e->getMessage()]);

        $search = ProspectSearch::find($this->searchId);

        if ($search && $search->status->isRunning()) {
            $search->addWarning('search_crashed');
            $search->status = SearchStatus::Failed;
            $search->finished_at = now();
            $search->save();
            app(\App\Services\Prospecting\ProspectingBilling::class)->refundAll($search);
        }
    }
}
