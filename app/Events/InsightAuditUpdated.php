<?php

namespace App\Events;

use App\Broadcasting\Channels;
use App\Models\InsightAudit;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An "Analisar agora" run moved: one more conversation read, the report being
 * written, or the report ready. Only counts — nothing a customer said.
 *
 * Now, not queued: a run already keeps the queue it shares busy, and a
 * progress line that arrives after the report is ready is no progress line.
 */
class InsightAuditUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public InsightAudit $audit) {}

    public function broadcastOn(): array
    {
        return [Channels::tenant($this->audit->tenant_id)];
    }

    public function broadcastAs(): string
    {
        return 'insight-audit-updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->audit->id,
            'status' => $this->audit->status,
            'to_read' => $this->audit->to_read,
            'settled' => $this->audit->settled(),
        ];
    }
}
