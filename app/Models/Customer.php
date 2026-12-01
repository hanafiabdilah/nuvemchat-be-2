<?php

namespace App\Models;

use App\Enums\Crm\CustomerStatus;
use App\Services\Access\ContactAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A person, above their channel contacts: the CRM's one identity per customer.
 * Each `contacts` row (one identity on one channel) links to one of these.
 */
class Customer extends Model
{
    protected $fillable = [
        'tenant_id',
        'name',
        'email',
        'phone',
        'company_id',
        'job_title',
        'owner_user_id',
        'status',
        'source',
        'custom_fields',
    ];

    protected $casts = [
        'status' => CustomerStatus::class,
        'custom_fields' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The channel identities this person writes from. Groups never link. */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * The connections given to the customer themselves, by an import. Where
     * their channel contacts belong is on each contact (Contact::connections).
     */
    public function connections(): BelongsToMany
    {
        return $this->belongsToMany(Connection::class, 'customer_connections');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(CrmTask::class);
    }

    public function relationships(): HasMany
    {
        return $this->hasMany(CustomerRelationship::class);
    }

    public function activities(): MorphMany
    {
        return $this->morphMany(CrmActivity::class, 'subject');
    }

    /** Every conversation of every linked contact. */
    public function conversations(): HasManyThrough
    {
        return $this->hasManyThrough(Conversation::class, Contact::class);
    }

    /**
     * The customers this user may open (ContactAccess). Their conversations
     * are another matter — those always go through Conversation::visibleTo(),
     * so being in charge of a customer does not open the threads they have on
     * somebody else's connection.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('customers.tenant_id', $user->tenant_id)
            ->when(! ContactAccess::seesAll($user), fn (Builder $q) => ContactAccess::customers($q, $user));
    }

    public function isVisibleTo(User $user): bool
    {
        return self::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }
}
