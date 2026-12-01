<?php

namespace App\Services\Access;

use App\Models\Connection;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;

/**
 * Who may see a contact, and everything the CRM keeps about them: the one
 * definition behind every `visibleTo()` scope of the contact book and the CRM.
 *
 * A person sees a customer when either is true:
 *  - the customer is on a connection they may open: one of their contacts
 *    belongs to it (contact_connections), or they were imported into it
 *    (customer_connections); or
 *  - they are the person in charge of the customer. That half is what keeps an
 *    customer imported without a connection, who has no conversation to take
 *    one from, on the screen of whoever looks after them.
 *
 * Both halves at once, on purpose: a customer of Ana's who writes to Bruno's
 * number is seen by the two of them. Bruno is answering them, and Ana still
 * looks after them. Their conversations stay apart — those are read through
 * Conversation::visibleTo(), which asks about the connection only.
 *
 * The owner, and anyone with `contacts.view-all`, sees the whole workspace.
 *
 * A lead, deal or task handed to somebody is seen by them whatever happens to
 * the customer: work assigned to a person must not disappear from their list.
 */
final class ContactAccess
{
    public const VIEW_ALL = 'contacts.view-all';

    /** Whether this person sees every contact of their workspace. */
    public static function seesAll(User $user): bool
    {
        return ! $user->isDeactivated()
            && ($user->canAccessAllConnections() || $user->checkPermissionTo(self::VIEW_ALL));
    }

    /**
     * Narrow a query on `customers`. The caller has already applied the tenant.
     */
    public static function customers(BuilderContract $query, User $user, string $table = 'customers'): void
    {
        $query->where(fn ($q) => $q
            ->where("{$table}.owner_user_id", $user->id)
            ->orWhere(fn ($on) => self::onAnyConnection($on, $table, self::connectionIds($user))));
    }

    /**
     * Through a channel contact, or given to the customer by an import.
     *
     * @param  array<int, int>  $connectionIds
     */
    private static function onAnyConnection(BuilderContract $query, string $table, array $connectionIds): void
    {
        $query
            ->whereExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('contacts as access_contacts')
                ->join('contact_connections as access_links', 'access_links.contact_id', '=', 'access_contacts.id')
                ->whereColumn('access_contacts.customer_id', "{$table}.id")
                ->whereIn('access_links.connection_id', $connectionIds))
            ->orWhereExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('customer_connections as access_given')
                ->whereColumn('access_given.customer_id', "{$table}.id")
                ->whereIn('access_given.connection_id', $connectionIds));
    }

    /**
     * Narrow a query on `contacts`: on one of their connections itself, or an
     * identity of a customer they see — the customer page lists all of a
     * person's identities, so the contact book must not disagree with it.
     */
    public static function contacts(BuilderContract $query, User $user): void
    {
        $query->where(fn ($q) => $q
            ->whereExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('contact_connections as own_links')
                ->whereColumn('own_links.contact_id', 'contacts.id')
                ->whereIn('own_links.connection_id', self::connectionIds($user)))
            ->orWhereExists(fn (Builder $exists) => self::customers(
                $exists->selectRaw('1')
                    ->from('customers as access_customers')
                    ->whereColumn('access_customers.id', 'contacts.customer_id'),
                $user,
                'access_customers',
            )));
    }

    /** "The customer this row is about is one they see", for a `customer_id` column. */
    public static function customerColumn(BuilderContract $query, User $user, string $column): void
    {
        $query->whereExists(fn (Builder $exists) => self::customers(
            $exists->selectRaw('1')
                ->from('customers as access_customers')
                ->whereColumn('access_customers.id', $column),
            $user,
            'access_customers',
        ));
    }

    /**
     * "This row is about a lead or a deal they are in charge of", for the
     * polymorphic subject of a task or a timeline entry.
     */
    public static function ownSubject(BuilderContract $query, User $user, string $table): void
    {
        foreach (['lead' => 'crm_leads', 'deal' => 'crm_deals'] as $type => $source) {
            $query->orWhere(fn ($q) => $q
                ->where("{$table}.subject_type", $type)
                ->whereExists(fn (Builder $exists) => $exists
                    ->selectRaw('1')
                    ->from($source.' as access_subjects')
                    ->whereColumn('access_subjects.id', "{$table}.subject_id")
                    ->where('access_subjects.owner_user_id', $user->id)));
        }
    }

    /**
     * The connections this person may filter a list by.
     *
     * Somebody who does not see every contact may only ask about their own
     * connections. "Which of my customers also write to Bruno" is a question
     * about Bruno's contacts.
     *
     * @param  array<int, int>  $connectionIds
     * @return array<int, int>
     */
    private static function askable(User $user, array $connectionIds): array
    {
        return self::seesAll($user)
            ? $connectionIds
            : array_values(array_intersect($connectionIds, self::connectionIds($user)));
    }

    /**
     * The customer list's filter: on any of these connections.
     *
     * @param  array<int, int>  $connectionIds
     */
    public static function customersOnConnections(BuilderContract $query, User $user, array $connectionIds): void
    {
        $query->where(fn ($q) => self::onAnyConnection($q, 'customers', self::askable($user, $connectionIds)));
    }

    /**
     * The contact book's filter: contacts that belong to any of these
     * connections, as its connection column says.
     *
     * @param  array<int, int>  $connectionIds
     */
    public static function onConnections(BuilderContract $query, User $user, array $connectionIds): void
    {
        $connectionIds = self::askable($user, $connectionIds);

        $query->whereExists(fn (Builder $exists) => $exists
            ->selectRaw('1')
            ->from('contact_connections as filter_links')
            ->whereColumn('filter_links.contact_id', 'contacts.id')
            ->whereIn('filter_links.connection_id', $connectionIds));
    }

    /**
     * Eager-load constraint for the connections shown beside a contact: all of
     * them, or only the ones this person may open.
     */
    public static function shownConnections(User $user): \Closure
    {
        return fn ($relation) => $relation
            ->select('connections.id', 'connections.name', 'connections.color', 'connections.channel')
            ->when(! self::seesAll($user), fn ($q) => $q->whereIn('connections.id', self::connectionIds($user)))
            ->orderBy('connections.name');
    }

    /**
     * What the dashboard draws for a connection.
     *
     * @return array{id: string, name: string|null, color: string|null, channel: string|null}
     */
    public static function presentConnection(Connection $connection): array
    {
        return [
            'id' => (string) $connection->id,
            'name' => $connection->name,
            'color' => $connection->color,
            'channel' => $connection->channel?->value,
        ];
    }

    /** @return array<int, int> */
    private static function connectionIds(User $user): array
    {
        return $user->accessibleConnectionIds();
    }
}
