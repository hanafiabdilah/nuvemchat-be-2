<?php

namespace App\Events;

use App\Broadcasting\Channels;
use App\Models\Broadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A campaign's progress moved.
 *
 * Emitted once per batch rather than once per recipient: a 5.000-person
 * campaign would otherwise put 5.000 frames on the wire to animate a bar that
 * only has a hundred or so visible positions. State changes (started, paused,
 * finished) always emit, so the dashboard never sits on a stale status waiting
 * for the next batch.
 *
 * Numbers only, never a recipient: it travels to the whole workspace, and who
 * a campaign writes to is for those who may see it (Broadcast::visibleTo).
 *
 * Note this class is about *campaign* progress and has nothing to do with
 * Laravel's broadcasting subsystem beyond travelling on it.
 */
class BroadcastProgress implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Broadcast $broadcast,
    ) {}

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            Channels::tenant($this->broadcast->tenant_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'broadcast-progress';
    }

    public function broadcastWith(): array
    {
        $sent = (int) $this->broadcast->sent_count;
        $failed = (int) $this->broadcast->failed_count;
        $skipped = (int) $this->broadcast->skipped_count;
        $total = (int) $this->broadcast->total_recipients;

        return [
            'id' => $this->broadcast->id,
            'status' => $this->broadcast->status->value,
            'total' => $total,
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            // Derived rather than counted: the pump updates this event's source
            // row in the same transaction as the counters, so subtracting is
            // both cheaper and more consistent than a second query.
            'pending' => max(0, $total - $sent - $failed - $skipped),
            'started_at' => $this->broadcast->started_at?->toIso8601String(),
            'finished_at' => $this->broadcast->finished_at?->toIso8601String(),
            'error' => $this->broadcast->error,
            'email_stats' => $this->broadcast->content_type === \App\Enums\Broadcast\ContentType::Email ? [
                'delivered' => (int) $this->broadcast->delivered_count,
                'opened' => (int) $this->broadcast->opened_count,
                'clicked' => (int) $this->broadcast->clicked_count,
                'bounced' => (int) $this->broadcast->bounced_count,
                'complained' => (int) $this->broadcast->complained_count,
                'unsubscribed' => (int) $this->broadcast->unsubscribed_count,
            ] : null,
        ];
    }
}
