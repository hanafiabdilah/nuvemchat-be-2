<?php

namespace App\Models;

use App\Services\Access\ContactAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One entry on a CRM timeline: what happened to a customer, company, lead or
 * deal, when, and who did it — or what someone logged (a note, a call, a
 * meeting, an e-mail). Written through App\Services\Crm\CrmTimeline only.
 */
class CrmActivity extends Model
{
    protected $fillable = [
        'tenant_id',
        'subject_type',
        'subject_id',
        'customer_id',
        'type',
        'body',
        'user_id',
        'conversation_id',
        'data',
        'occurred_at',
    ];

    protected $casts = [
        'data' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The entries this user may read: what they did themselves, what is about
     * a customer, lead or deal they see (ContactAccess), and what is about a
     * company.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('crm_activities.tenant_id', $user->tenant_id)
            ->when(! ContactAccess::seesAll($user), fn (Builder $q) => $q->where(function (Builder $w) use ($user) {
                $w->where('crm_activities.user_id', $user->id)
                    ->orWhereNull('crm_activities.customer_id')
                    ->orWhere(fn (Builder $c) => ContactAccess::customerColumn($c, $user, 'crm_activities.customer_id'));
                ContactAccess::ownSubject($w, $user, 'crm_activities');
            }));
    }
}
