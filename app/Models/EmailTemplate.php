<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ready-made e-mail (see the create_email_templates migration).
 * `user_id` null = the workspace's; set = that person's own.
 */
class EmailTemplate extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'created_by',
        'name',
        'subject',
        'html',
        'format',
        'attachments',
    ];

    protected $casts = [
        'attachments' => 'array',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The workspace's templates plus this person's own. */
    public function scopeAvailableTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('tenant_id', $user->tenant_id)
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', $user->id));
    }

    public function isShared(): bool
    {
        return $this->user_id === null;
    }

    /** Shared ones are the permission's; a personal one only its author's. */
    public function isEditableBy(User $user): bool
    {
        if ((int) $this->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        return $this->isShared()
            ? $user->can('email-templates.manage')
            : (int) $this->user_id === (int) $user->id;
    }

    /** @return list<int> */
    public function attachmentIds(): array
    {
        return array_values(array_map('intval', (array) ($this->attachments ?? [])));
    }
}
