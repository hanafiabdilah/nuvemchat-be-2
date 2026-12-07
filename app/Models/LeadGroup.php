<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of leads — a chain and its branches, a region, a fair's visitors.
 * A lead is in at most one group; deleting a group keeps its leads.
 */
class LeadGroup extends Model
{
    protected $table = 'crm_lead_groups';

    protected $fillable = ['tenant_id', 'name', 'description', 'owner_user_id', 'company_id'];

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'group_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
