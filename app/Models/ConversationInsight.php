<?php

namespace App\Models;

use App\Enums\Insights\Confidence;
use App\Enums\Insights\ConversationType;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\Sentiment;
use App\Enums\Insights\ValueSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the AI analyst read in one conversation — resolved (read on its own
 * when it closes) or picked up by an "Analisar agora" run.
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
        'customer_intent',
        'conversation_type',
        'outcome',
        'outcome_source',
        'lost_reason',
        'lost_reason_detail',
        'estimated_value_cents',
        'value_source',
        'resolved',
        'customer_asked_for_human',
        'handoff_done',
        'recorded_sales_cents',
        'currency',
        'summary',
        'suggested_follow_up',
        'sentiment_at_end',
        'confidence',
        'issues_dropped',
        'transcript_cut',
        'cache_key',
        'error',
        'hub_run_id',
        'model',
        'prompt_version',
        'cost_usd',
        'input_tokens',
        'cached_input_tokens',
        'output_tokens',
        'resolved_at',
        'analyzed_at',
    ];

    protected $casts = [
        'conversation_type' => ConversationType::class,
        'outcome' => Outcome::class,
        'lost_reason' => LostReason::class,
        'value_source' => ValueSource::class,
        'sentiment_at_end' => Sentiment::class,
        'confidence' => Confidence::class,
        'resolved' => 'boolean',
        'customer_asked_for_human' => 'boolean',
        'handoff_done' => 'boolean',
        'transcript_cut' => 'boolean',
        'issues_dropped' => 'integer',
        'input_tokens' => 'integer',
        'cached_input_tokens' => 'integer',
        'output_tokens' => 'integer',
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

    public function issues(): HasMany
    {
        return $this->hasMany(ConversationInsightIssue::class);
    }
}
