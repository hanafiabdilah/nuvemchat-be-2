<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's preferences as the analyst has read them across every analysed
 * conversation — kept on the contact, because they outlive the thread.
 */
class ContactInsight extends Model
{
    protected $fillable = [
        'tenant_id',
        'contact_id',
        'profile',
        'conversations_analyzed',
        'last_conversation_id',
    ];

    protected $casts = [
        'profile' => 'array',
        'conversations_analyzed' => 'integer',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
