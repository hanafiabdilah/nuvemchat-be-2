<?php

namespace App\Models;

use App\Enums\Insights\Intent;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the AI analyst read in one resolved conversation.
 */
class ConversationInsight extends Model
{
    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'conversation_id',
        'connection_id',
        'contact_id',
        'status',
        'analyzed_up_to_message_id',
        'intent',
        'outcome',
        'outcome_source',
        'lost_reason',
        'lost_reason_detail',
        'estimated_value_cents',
        'recorded_sales_cents',
        'currency',
        'summary',
        'error',
        'hub_run_id',
        'model',
        'cost_usd',
        'resolved_at',
        'analyzed_at',
    ];

    protected $casts = [
        'intent' => Intent::class,
        'outcome' => Outcome::class,
        'lost_reason' => LostReason::class,
        'estimated_value_cents' => 'integer',
        'recorded_sales_cents' => 'integer',
        'cost_usd' => 'float',
        'resolved_at' => 'datetime',
        'analyzed_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function agents(): HasMany
    {
        return $this->hasMany(ConversationInsightAgent::class);
    }
}
