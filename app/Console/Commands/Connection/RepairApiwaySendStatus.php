<?php

namespace App\Console\Commands\Connection;

use App\Enums\Connection\Channel;
use App\Enums\Message\SenderType;
use App\Models\Message;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\ApiwaySendResponse;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Corrects API Way messages stored as sent when the core had said otherwise.
 *
 * Until Nov 2026 a refused or timed-out send was stored like any other, with
 * one tick. The core's answer was stored with it, so the truth is still in the
 * row: this reads it and marks the message failed or unconfirmed, the same way
 * a send is marked now. It sends nothing. Safe to run again — a corrected row
 * is no longer picked up.
 */
class RepairApiwaySendStatus extends Command
{
    protected $signature = 'apiway:repair-send-status
        {--tenant= : Only this workspace}
        {--dry-run : Count what would change without changing it}';

    protected $description = 'Mark API Way messages that were wrongly stored as sent as failed or unconfirmed';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tenantId = $this->option('tenant');
        $counts = [ApiwaySendQueue::FAILED => 0, ApiwaySendQueue::UNCONFIRMED => 0];

        Message::query()
            ->where('external_id', '')
            ->where('sender_type', SenderType::Outgoing)
            ->whereNotNull('meta->error')
            ->whereNull('meta->'.ApiwaySendQueue::META_KEY)
            ->whereHas('conversation.connection', fn ($query) => $query
                ->where('channel', Channel::WhatsappApiway)
                ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId)))
            ->chunkById(200, function (Collection $messages) use (&$counts, $dryRun) {
                foreach ($messages as $message) {
                    $code = $message->meta['error'] ?? null;

                    if (! is_string($code) || $code === '') {
                        continue;
                    }

                    // Every row this finds is from before the core cancelled
                    // what it timed out on, so those may have gone out.
                    $unconfirmed = ApiwaySendResponse::bodyLeavesItOpen($message->meta, timeoutCancels: false);
                    $counts[$unconfirmed ? ApiwaySendQueue::UNCONFIRMED : ApiwaySendQueue::FAILED]++;

                    if ($dryRun) {
                        continue;
                    }

                    // Quietly: the observers on Message act on new messages (a
                    // lead moving stage, a gallery entry) and this is an old
                    // one. Timestamps still move, so dashboards pick it up.
                    $message->forceFill([
                        'meta' => array_merge($message->meta, [
                            ApiwaySendQueue::META_KEY => $unconfirmed
                                ? ApiwaySendQueue::unconfirmedState()
                                : array_merge(ApiwaySendQueue::unconfirmedState(), [
                                    'status' => ApiwaySendQueue::FAILED,
                                    'error_code' => $code,
                                ]),
                        ]),
                        'error' => $unconfirmed ? $message->error : ApiwaySendQueue::failureCopy($code),
                    ])->saveQuietly();
                }
            });

        $this->info(sprintf(
            '%s%d marked as failed, %d marked as unconfirmed.',
            $dryRun ? '[dry run] ' : '',
            $counts[ApiwaySendQueue::FAILED],
            $counts[ApiwaySendQueue::UNCONFIRMED],
        ));

        return self::SUCCESS;
    }
}
