<?php

namespace App\Jobs;

use App\Models\FeedSparkTransfer;
use App\Services\FeedSpark\FeedSparkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Deliver one Feed Spark transfer, repeating with the same reference until Feed
 * Spark answers. Repeating is always safe — the same reference never credits
 * twice — and giving up is not: a transfer still pending when the tries run out
 * is picked up again by `feed-spark:retry-transfers`.
 */
class SendFeedSparkTransfer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 8;

    public int $timeout = 60;

    /** @var list<int> */
    private const BACKOFF = [10, 30, 60, 300];

    public function __construct(public int $transferId) {}

    public function handle(FeedSparkService $feedSpark): void
    {
        $transfer = FeedSparkTransfer::find($this->transferId);

        if ($transfer === null) {
            return;
        }

        if (! $feedSpark->deliver($transfer)) {
            $this->release(self::BACKOFF[min(max($this->attempts() - 1, 0), count(self::BACKOFF) - 1)]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        // Deliberately no reversal: an unanswered transfer may have been
        // credited. The sweep keeps trying with the same reference.
        Log::error('Feed Spark transfer still unconfirmed after every try', [
            'feed_spark_transfer_id' => $this->transferId,
            'error' => $e?->getMessage(),
        ]);
    }
}
