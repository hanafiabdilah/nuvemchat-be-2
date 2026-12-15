<?php

namespace App\Support;

use App\Enums\Customer\CustomerCategory;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customers the Back Office's numbers are about: everyone but courtesy
 * workspaces. Every business figure (customers, growth, revenue, conversation
 * volume) starts from here, so none of them can remember the rule while
 * another forgets it.
 *
 * Deliberately NOT used by the figures that measure what the platform spends
 * or whether it works — AI cost, storage, the CNPJá quota, Live, Health. A
 * courtesy workspace's AI run costs the same dollars and its broken channel is
 * just as broken; leaving it out there would hide a bill, not clean a number.
 */
final class CountedCustomers
{
    /** @return Builder<Tenant> */
    public static function tenants(): Builder
    {
        return Tenant::query()->where('tenants.category', '!=', CustomerCategory::Courtesy->value);
    }

    /**
     * The workspaces left out. A list rather than a join: they are a handful,
     * and every table below names its tenant differently.
     *
     * @return list<int>
     */
    public static function excludedIds(): array
    {
        return Tenant::query()
            ->where('category', CustomerCategory::Courtesy->value)
            ->pluck('id')
            ->all();
    }

    /** @return Builder<User> */
    public static function users(): Builder
    {
        return User::query()->whereNotNull('tenant_id')->whereNotIn('tenant_id', self::excludedIds());
    }

    /** @return Builder<Connection> */
    public static function connections(): Builder
    {
        return Connection::query()->whereNotIn('tenant_id', self::excludedIds());
    }

    /** @return Builder<Contact> */
    public static function contacts(): Builder
    {
        return Contact::query()->whereNotIn('tenant_id', self::excludedIds());
    }

    /** @return Builder<Conversation> */
    public static function conversations(): Builder
    {
        $excluded = self::excludedIds();

        // Conversations have no tenant of their own; it is their connection's.
        return Conversation::query()->when($excluded !== [], fn ($q) => $q->whereNotIn(
            'connection_id',
            Connection::query()->whereIn('tenant_id', $excluded)->select('id'),
        ));
    }

    /** @return Builder<Invoice> */
    public static function invoices(): Builder
    {
        // Qualified: the revenue by plan joins subscriptions, which has a tenant_id too.
        return Invoice::query()->whereNotIn('invoices.tenant_id', self::excludedIds());
    }
}
