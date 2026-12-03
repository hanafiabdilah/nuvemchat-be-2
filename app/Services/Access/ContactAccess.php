<?php

namespace App\Services\Access;

use App\Enums\Connection\ContactVisibility;
use App\Models\Connection;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;

/**
 * Who may see a contact, and everything the CRM keeps about them: the one
 * definition behind every `visibleTo()` scope of the contact book and the CRM.
 *
 * A person sees a customer when any of these is true:
 *  - the customer is on a connection they may open whose contacts are the
 *    team's (ContactVisibility::Team, the default): one of their contacts
 *    belongs to it (contact_connections), or they were imported into it
 *    (customer_connections);
 *  - on a connection they may open whose contacts are each attendant's
 *    (ContactVisibility::Handler — one number shared by several people), they
 *    are the attendant of one of the customer's conversations there. Read from
 *    `conversations.user_id`, so nothing in the inbox writes anything for it:
 *    whoever accepts, takes over or is transferred a conversation simply is
 *    its attendant. A transfer therefore moves the customer to the new
 *    attendant, unless the previous one has another conversation of theirs
 *    or is in charge of them;
 *  - they are the person in charge of the customer. That keeps a customer
 *    with no conversation (an import) on the screen of whoever looks after
 *    them.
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
        ['team' => $team, 'handler' => $handled] = self::split($user);

        $query->where(function ($q) use ($table, $user, $team, $handled) {
            $q->where("{$table}.owner_user_id", $user->id)
                ->orWhere(fn ($on) => self::onAnyConnection($on, $table, $team));

            if ($handled !== []) {
                $q->orWhereExists(fn (Builder $exists) => $exists
                    ->selectRaw('1')
                    ->from('contacts as handled_contacts')
                    ->join('conversations as handled', 'handled.contact_id', '=', 'handled_contacts.id')
                    ->whereColumn('handled_contacts.customer_id', "{$table}.id")
                    ->where('handled.user_id', $user->id)
                    ->whereIn('handled.connection_id', $handled));
            }
        });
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
        ['team' => $team, 'handler' => $handled] = self::split($user);

        $query->where(fn ($q) => $q
            ->whereExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('contact_connections as own_links')
                ->whereColumn('own_links.contact_id', 'contacts.id')
                ->whereIn('own_links.connection_id', $team))
            // A group is a chat, not somebody's customer: seen on any
            // connection the person may open, whatever its setting.
            ->orWhere(fn ($group) => $group
                ->where('contacts.is_group', true)
                ->whereExists(fn (Builder $exists) => $exists
                    ->selectRaw('1')
                    ->from('contact_connections as group_links')
                    ->whereColumn('group_links.contact_id', 'contacts.id')
                    ->whereIn('group_links.connection_id', self::connectionIds($user))))
            ->when($handled !== [], fn ($handledQuery) => $handledQuery->orWhereExists(fn (Builder $exists) => $exists
                ->selectRaw('1')
                ->from('conversations as handled')
                ->whereColumn('handled.contact_id', 'contacts.id')
                ->where('handled.user_id', $user->id)
                ->whereIn('handled.connection_id', $handled)))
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

    /**
     * The connections they may open, split by who sees their contacts.
     *
     * Read every time rather than remembered: a queue worker keeps a user
     * object for many jobs, and a setting changed in the meantime must apply
     * to the next one. It is one lookup by primary key over a handful of ids.
     *
     * @return array{team: array<int, int>, handler: array<int, int>}
     */
    private static function split(User $user): array
    {
        $ids = self::connectionIds($user);
        $handler = $ids === [] ? [] : Connection::query()
            ->whereIn('id', $ids)
            ->where('contact_visibility', ContactVisibility::Handler->value)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'team' => array_values(array_diff($ids, $handler)),
            'handler' => $handler,
        ];
    }

    /**
     * Their connections whose contacts the whole team sees.
     *
     * @return array<int, int>
     */
    public static function teamConnectionIds(User $user): array
    {
        return self::split($user)['team'];
    }

    /**
     * Their connections where each attendant sees only the customers they
     * handled.
     *
     * @return array<int, int>
     */
    public static function handledConnectionIds(User $user): array
    {
        return self::split($user)['handler'];
    }
}
