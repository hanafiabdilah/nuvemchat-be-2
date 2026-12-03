<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "Analisar agora" run: the period and filters the customer chose, its
 * progress, the figures code computed, the written report, and what it really
 * cost. Kept so a report is reopened for free.
 */
class InsightAudit extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_SUMMARIZING = 'summarizing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'status',
        'period_from',
        'period_to',
        'timezone',
        'filters',
        'to_read',
        'done',
        'reused',
        'failed',
        'metrics',
        'totals',
        'report',
        'cost_usd',
        'input_tokens',
        'cached_input_tokens',
        'output_tokens',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'period_from' => 'datetime',
        'period_to' => 'datetime',
        'filters' => 'array',
        'metrics' => 'array',
        'totals' => 'array',
        'report' => 'array',
        'cost_usd' => 'float',
        'to_read' => 'integer',
        'done' => 'integer',
        'reused' => 'integer',
        'failed' => 'integer',
        'input_tokens' => 'integer',
        'cached_input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(InsightAuditConversation::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_RUNNING, self::STATUS_SUMMARIZING], true);
    }

    /** Conversations whose reading is over, one way or another. */
    public function settled(): int
    {
        return $this->done + $this->reused + $this->failed;
    }
}
