<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One conversation an "Analisar agora" run reads, and how its reading went. */
class InsightAuditConversation extends Model
{
    public const PENDING = 'pending';

    /** Claimed by a lane and being read right now. */
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const REUSED = 'reused';

    public const FAILED = 'failed';

    protected $fillable = [
        'insight_audit_id',
        'conversation_id',
        'conversation_insight_id',
        'status',
        'error',
    ];

    public function audit(): BelongsTo
    {
        return $this->belongsTo(InsightAudit::class, 'insight_audit_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function insight(): BelongsTo
    {
        return $this->belongsTo(ConversationInsight::class, 'conversation_insight_id');
    }
}
