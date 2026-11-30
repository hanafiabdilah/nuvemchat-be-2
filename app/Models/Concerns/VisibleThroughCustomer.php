<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Services\Access\ContactAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see a lead or a deal: whoever may see the customer it is about
 * (ContactAccess), and the person in charge of it.
 */
trait VisibleThroughCustomer
{
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $table = $this->getTable();

        return $query
            ->where($table.'.tenant_id', $user->tenant_id)
            ->when(! ContactAccess::seesAll($user), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where($table.'.owner_user_id', $user->id)
                ->orWhere(fn (Builder $c) => ContactAccess::customerColumn($c, $user, $table.'.customer_id'))));
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }
}
