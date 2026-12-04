<?php

namespace App\Jobs;

use App\Enums\Prospecting\CrawlStatus;
use App\Models\Prospect;
use App\Services\Prospecting\ProspectingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads one prospect's website for its WhatsApp and profiles.
 *
 * ⚠️ Timeout budget: robots.txt (5 s) + max_pages × (connect 5 + read 8) = 83 s
 * at the defaults. Whatever happens, the prospect leaves `pending` — the search
 * only completes when none is left there.
 */
class CrawlProspectWebsite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $prospectId) {}

    public function handle(ProspectingService $service): void
    {
        $prospect = Prospect::find($this->prospectId);

        if (! $prospect || $prospect->crawl_status !== CrawlStatus::Pending) {
            return;
        }

        try {
            $service->enrich($prospect);
        } catch (Throwable $e) {
            Log::warning('Prospecting: website crawl failed', ['prospect_id' => $prospect->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $prospect->update(['crawl_status' => CrawlStatus::Failed, 'crawl_error' => 'error']);
        } finally {
            $service->finishIfDone($prospect->prospect_search_id);
        }
    }

    public function failed(Throwable $e): void
    {
        $prospect = Prospect::find($this->prospectId);

        if ($prospect && $prospect->crawl_status === CrawlStatus::Pending) {
            $prospect->update(['crawl_status' => CrawlStatus::Failed, 'crawl_error' => 'timeout']);
            app(ProspectingService::class)->finishIfDone($prospect->prospect_search_id);
        }
    }
}
