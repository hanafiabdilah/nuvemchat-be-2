<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The analyst's review of one attendant in one conversation.
 *
 * Only people who actually wrote in the thread get a row — attribution is per
 * message, not per assignee, because a conversation can pass through the bot,
 * a flow and two people before it closes.
 */
class ConversationInsightAgent extends Model
{
    protected $fillable = [
        'conversation_insight_id',
        'tenant_id',
        'conversation_id',
        'user_id',
        'messages_count',
        'score',
        'strengths',
        'improvements',
        'evidence',
        'resolved_at',
    ];

    protected $casts = [
        'messages_count' => 'integer',
        'score' => 'integer',
        'strengths' => 'array',
        'improvements' => 'array',
        'evidence' => 'array',
        'resolved_at' => 'datetime',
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
