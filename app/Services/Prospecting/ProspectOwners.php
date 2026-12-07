<?php

namespace App\Services\Prospecting;

use App\Enums\Prospecting\ProspectStatus;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Prospect;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Whose portfolio a known prospect is already in: the people in charge of the
 * lead or customer it matched, the attendants who talked to it, and the
 * connections (numbers) it is on. Shown as a label so a salesperson sees
 * "already Fábio's" before calling a business someone else is working.
 *
 * Read when the list is served, not stored with the match: leads change
 * hands and conversations get transferred, and a label frozen at search time
 * would name the person who had it last month. Everyone in the workspace sees
 * the names, by decision — the label exists to stop two people working the
 * same business.
 */
class ProspectOwners
{
    /** Past this many names the label is a list nobody reads. */
    private const MAX_USERS = 5;

    private const MAX_CONNECTIONS = 5;

    /**
     * @param  iterable<Prospect>  $prospects
     * @return array<int, array{users: list<array{id: int, name: string, role: string}>, connections: list<array{id: int, name: string}>}>
     *                                                                                                                                     keyed by prospect id; prospects with no portfolio are left out
     */
    public function for(int $tenantId, iterable $prospects): array
    {
        $refs = [];
        foreach ($prospects as $prospect) {
            if ($prospect->status !== ProspectStatus::Known || ! is_array($prospect->known)) {
                continue;
            }

            $list = $prospect->known['matches'] ?? [['type' => $prospect->known['type'] ?? null, 'id' => $prospect->known['id'] ?? null]];
            $refs[$prospect->id] = collect($list)
                ->filter(fn ($ref) => in_array($ref['type'] ?? null, ['lead', 'customer', 'contact'], true) && ! empty($ref['id']))
                ->map(fn ($ref) => ['type' => $ref['type'], 'id' => (int) $ref['id']])
                ->values()
                ->all();
        }

        $refs = array_filter($refs);
        if ($refs === []) {
            return [];
        }

        $all = collect($refs)->flatten(1);
        $idsOf = fn (string $type) => $all->where('type', $type)->pluck('id')->unique()->values()->all();

        $leads = Lead::query()->where('tenant_id', $tenantId)->whereIn('id', $idsOf('lead'))
            ->get(['id', 'owner_user_id', 'customer_id', 'conversation_id'])->keyBy('id');

        $directContacts = Contact::query()->where('tenant_id', $tenantId)->whereIn('id', $idsOf('contact'))
            ->get(['id', 'customer_id'])->keyBy('id');

        $customerIds = collect($idsOf('customer'))
            ->merge($leads->pluck('customer_id'))
            ->merge($directContacts->pluck('customer_id'))
            ->filter()->unique()->values()->all();

        $customers = Customer::query()->where('tenant_id', $tenantId)->whereIn('id', $customerIds)
            ->get(['id', 'owner_user_id'])->keyBy('id');

        // A customer reaches people through its contacts: their connections and conversations are its own.
        $customerContacts = Contact::query()->where('tenant_id', $tenantId)->whereIn('customer_id', $customers->keys())
            ->get(['id', 'customer_id'])->groupBy('customer_id')->map(fn (Collection $rows) => $rows->pluck('id')->all());

        $contactIds = $directContacts->keys()->merge($customerContacts->flatten())->unique()->values()->all();

        $contactConnections = $contactIds === [] ? collect() : DB::table('contact_connections')
            ->whereIn('contact_id', $contactIds)->get(['contact_id', 'connection_id'])
            ->groupBy('contact_id')->map(fn (Collection $rows) => $rows->pluck('connection_id')->all());

        $customerConnections = $customers->isEmpty() ? collect() : DB::table('customer_connections')
            ->whereIn('customer_id', $customers->keys())->get(['customer_id', 'connection_id'])
            ->groupBy('customer_id')->map(fn (Collection $rows) => $rows->pluck('connection_id')->all());

        // Who talked to the contact, newest first: one row per contact, attendant and number.
        $conversations = $contactIds === [] ? collect() : Conversation::query()
            ->whereIn('contact_id', $contactIds)
            ->whereNotNull('user_id')
            ->selectRaw('contact_id, user_id, connection_id, max(id) as last_id')
            ->groupBy('contact_id', 'user_id', 'connection_id')
            ->orderByDesc('last_id')
            ->get()
            ->groupBy('contact_id');

        $leadConversations = Conversation::query()
            ->whereIn('id', $leads->pluck('conversation_id')->filter()->unique()->values()->all())
            ->get(['id', 'user_id', 'connection_id'])->keyBy('id');

        // What each prospect points at, before the names are read.
        $portfolios = [];
        foreach ($refs as $prospectId => $list) {
            $owners = [];
            $attendants = [];
            $connections = [];
            $contacts = [];
            $customerSet = [];

            foreach ($list as $ref) {
                if ($ref['type'] === 'lead' && ($lead = $leads->get($ref['id']))) {
                    $owners[] = $lead->owner_user_id;
                    if ($lead->customer_id) {
                        $customerSet[] = $lead->customer_id;
                    }
                    if ($lead->conversation_id && ($conversation = $leadConversations->get($lead->conversation_id))) {
                        $attendants[] = $conversation->user_id;
                        $connections[] = $conversation->connection_id;
                    }
                } elseif ($ref['type'] === 'customer') {
                    $customerSet[] = $ref['id'];
                } elseif ($ref['type'] === 'contact' && ($contact = $directContacts->get($ref['id']))) {
                    $contacts[] = $contact->id;
                    if ($contact->customer_id) {
                        $customerSet[] = $contact->customer_id;
                    }
                }
            }

            foreach (array_unique($customerSet) as $customerId) {
                if (! ($customer = $customers->get($customerId))) {
                    continue;
                }
                $owners[] = $customer->owner_user_id;
                array_push($connections, ...($customerConnections->get($customerId) ?? []));
                array_push($contacts, ...($customerContacts->get($customerId) ?? []));
            }

            foreach (array_unique($contacts) as $contactId) {
                array_push($connections, ...($contactConnections->get($contactId) ?? []));
                foreach ($conversations->get($contactId) ?? [] as $row) {
                    $attendants[] = $row->user_id;
                    $connections[] = $row->connection_id;
                }
            }

            $owners = array_values(array_unique(array_filter($owners)));
            $attendants = array_values(array_diff(array_unique(array_filter($attendants)), $owners));
            $connections = array_values(array_unique(array_filter($connections)));

            if ($owners !== [] || $attendants !== [] || $connections !== []) {
                $portfolios[$prospectId] = compact('owners', 'attendants', 'connections');
            }
        }

        if ($portfolios === []) {
            return [];
        }

        $userIds = collect($portfolios)->flatMap(fn ($p) => [...$p['owners'], ...$p['attendants']])->unique()->values()->all();
        $users = User::query()->where('tenant_id', $tenantId)->whereIn('id', $userIds)->pluck('name', 'id');

        $connectionIds = collect($portfolios)->flatMap(fn ($p) => $p['connections'])->unique()->values()->all();
        $connectionNames = Connection::query()->where('tenant_id', $tenantId)->whereIn('id', $connectionIds)->pluck('name', 'id');

        $result = [];
        foreach ($portfolios as $prospectId => $portfolio) {
            $people = collect($portfolio['owners'])->map(fn ($id) => ['id' => $id, 'role' => 'owner'])
                ->merge(collect($portfolio['attendants'])->map(fn ($id) => ['id' => $id, 'role' => 'attendant']))
                ->filter(fn ($p) => $users->has($p['id']))
                ->map(fn ($p) => ['id' => (int) $p['id'], 'name' => (string) $users->get($p['id']), 'role' => $p['role']])
                ->take(self::MAX_USERS)
                ->values()
                ->all();

            $numbers = collect($portfolio['connections'])
                ->filter(fn ($id) => $connectionNames->has($id))
                ->map(fn ($id) => ['id' => (int) $id, 'name' => (string) $connectionNames->get($id)])
                ->take(self::MAX_CONNECTIONS)
                ->values()
                ->all();

            if ($people !== [] || $numbers !== []) {
                $result[$prospectId] = ['users' => $people, 'connections' => $numbers];
            }
        }

        return $result;
    }

    /** Hands each prospect its portfolio, for ProspectResource to read. */
    public function attach(int $tenantId, iterable $prospects): void
    {
        $owners = $this->for($tenantId, $prospects);

        foreach ($prospects as $prospect) {
            $prospect->setRelation('portfolio', $owners[$prospect->id] ?? null);
        }
    }
}
