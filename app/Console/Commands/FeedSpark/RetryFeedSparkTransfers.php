<?php

namespace App\Console\Commands\FeedSpark;

use App\Enums\FeedSpark\FeedSparkTransferStatus;
use App\Jobs\SendFeedSparkTransfer;
use App\Models\FeedSparkTransfer;
use Illuminate\Console\Command;

/**
 * The safety net under SendFeedSparkTransfer: every transfer still pending after
 * its job gave up (Feed Spark down for longer than the job's backoff) is tried
 * again with its own reference. Never reverses anything — only Feed Spark
 * refusing a transfer does that.
 */
class RetryFeedSparkTransfers extends Command
{
    protected $signature = 'feed-spark:retry-transfers {--days=7 : Ignore transfers older than this}';

    protected $description = 'Retry Feed Spark transfers that were debited but never confirmed';

    public function handle(): int
    {
        $ids = FeedSparkTransfer::query()
            ->where('status', FeedSparkTransferStatus::Pending->value)
            ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
            ->where(fn ($q) => $q->whereNull('last_attempt_at')->orWhere('last_attempt_at', '<', now()->subMinutes(15)))
            ->where('created_at', '<', now()->subMinutes(5))
            ->pluck('id');

        foreach ($ids as $id) {
            SendFeedSparkTransfer::dispatch((int) $id);
        }

        $this->info("Retried {$ids->count()} transfer(s).");

        return self::SUCCESS;
    }
}
