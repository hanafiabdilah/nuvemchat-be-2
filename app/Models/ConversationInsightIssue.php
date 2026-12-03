<?php

namespace App\Models;

use App\Enums\Insights\IssueCategory;
use App\Enums\Insights\IssueCause;
use App\Enums\Insights\Severity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One service mistake the analyst found, with the messages and the exact
 * quote that prove it. Kept only after code checked that every cited message
 * is in the conversation and that the quote is really in one of them.
 */
class ConversationInsightIssue extends Model
{
    protected $fillable = [
        'conversation_insight_id',
        'tenant_id',
        'conversation_id',
        'category',
        'caused_by',
        'severity',
        'message_ids',
        'quote',
        'what_should_have_happened',
        'user_id',
        'ai_hub_agent_id',
    ];

    protected $casts = [
        'category' => IssueCategory::class,
        'caused_by' => IssueCause::class,
        'severity' => Severity::class,
        'message_ids' => 'array',
    ];

    public function insight(): BelongsTo
    {
        return $this->belongsTo(ConversationInsight::class, 'conversation_insight_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
