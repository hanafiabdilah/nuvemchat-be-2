<?php

namespace App\Http\Controllers\Api;

use App\Enums\Connection\Channel;
use App\Enums\Connection\ContactVisibility;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Customer;
use App\Services\Access\ContactAccess;
use App\Services\Contact\ContactService;
use App\Services\Contact\ContactTags;
use App\Services\Crm\CustomerFilter;
use App\Services\Crm\CustomerService;
use App\Services\Flow\FlowLanguages;
use App\Services\Flow\FlowLocalization;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ContactController extends Controller
{
    public function index(Request $request)
    {
        $per_page = $request->query('per_page', 50);
        $search = $request->query('search');
        // One value or many. The contact book filters on several channels at
        // once — "WhatsApp and Telegram" is an ordinary question — while the
        // broadcast picker still sends a single one.
        $channels = array_filter((array) $request->query('channel', []));
        $addressType = $request->query('address_type');
        $optedOut = $request->query('opted_out');
        $tags = array_filter((array) $request->query('tags', []));
        $connections = array_filter(array_map('intval', (array) $request->query('connection', [])));
        $user = $request->user();

        // Group contacts represent group chats, not people — keep them out of
        // the contact book (and out of the new-conversation picker).
        $contacts = Contact::query()
            ->visibleTo($user)
            ->where('is_group', false)
            // Eager-loaded because ContactResource serializes tags and the
            // reservation marker on every row: without it a 50-contact page
            // is 100 extra queries.
            ->with(['tags', 'openReservations.tenant', 'connections' => ContactAccess::shownConnections($user)])
            ->when($search, function ($query, $search) {
                // Grouped: without the closure the OR branches escape the
                // tenant and is_group conditions and the search returns every
                // workspace's contacts.
                $query->where(function ($q) use ($search) {
                    $q->where('contacts.name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('external_id', 'like', "%{$search}%");
                });
            })
            ->when($channels, function ($query, $channels) {
                $query->whereIn('channel', $channels);
            })
            ->when($connections, function ($query, $connections) use ($user) {
                ContactAccess::onConnections($query, $user, $connections);
            })
            // Who has asked to be left out of campaigns. Nothing in the product
            // could list them before: the flag was writable in the edit form and
            // readable nowhere, so "who did we exclude" had no answer.
            // Any of the selected tags, not all of them: the filter bar's other
            // multi-selects widen a search, and a set of tags that narrows to
            // nothing the moment you pick a second one reads like it is broken.
            ->when($tags, function ($query, $tags) {
                $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tags));
            })
            ->when($optedOut !== null && $optedOut !== '', function ($query) use ($optedOut) {
                filter_var($optedOut, FILTER_VALIDATE_BOOLEAN)
                    ? $query->whereNotNull('broadcast_opted_out_at')
                    : $query->whereNull('broadcast_opted_out_at');
            })
            // Broader than `channel`, for the broadcast recipient picker: a
            // contact saved under API Way is reachable by a WhatsApp Official
            // campaign too, because both address people by phone number.
            ->when($addressType, function ($query, $addressType) {
                $query->whereIn('channel', $this->channelsAddressedBy($addressType));
            })
            // The channel contacts of a CRM segment's customers — a campaign to
            // "VIP customers who wrote in the last 30 days" without retyping it.
            ->when($request->query('segment_id'), function ($query, $segmentId) use ($request) {
                $customers = CustomerFilter::query($request->user(), ['segment_id' => (int) $segmentId])->select('customers.id');
                $query->whereIn('customer_id', $customers);
            })
            ->orderBy('created_at', 'desc')
            ->paginate($per_page);

        return ContactResource::collection($contacts);
    }

    /**
     * Channels whose contacts share an address shape, so a campaign on one can
     * reach contacts saved under another.
     *
     * @return array<int, string>
     */
    private function channelsAddressedBy(string $addressType): array
    {
        return collect(Channel::cases())
            ->filter(fn (Channel $channel) => $channel->broadcastAddressType()->value === $addressType)
            ->map(fn (Channel $channel) => $channel->value)
            ->values()
            ->all();
    }

    public function store(Request $request)
    {
        // Validate request
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string'],
            'connection_id' => ['required', 'exists:connections,id'],
        ]);

        // Get connection and verify it belongs to the user's tenant
        $connection = Connection::where('id', $validated['connection_id'])
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

        if (! $request->user()->canAccessConnection($connection)) {
            return response()->json([
                'message' => __('access.connection_forbidden', [], $request->user()->localeCode()),
                'code' => 'connection_forbidden',
            ], 403);
        }

        try {
            $contactService = new ContactService;
            $contact = $contactService->addContact($connection, $validated);

            // On a number where each attendant sees only their own customers,
            // somebody who adds a contact would lose it the moment it was
            // saved, before any conversation made it theirs.
            if ($connection->contact_visibility === ContactVisibility::Handler && ! ContactAccess::seesAll($request->user())) {
                Customer::query()
                    ->whereKey($contact->fresh()->customer_id)
                    ->whereNull('owner_user_id')
                    ->update(['owner_user_id' => $request->user()->id]);
            }

            return new ContactResource($contact);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to create contact',
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            // Campaign opt-out. Usually set by the customer replying "PARAR"
            // (see OptOutDetector), but an agent has to be able to record a
            // request that came in by phone, and to undo a false positive.
            'broadcast_opted_out' => ['sometimes', 'boolean'],
            // The language a flow set to "answer in the customer's language"
            // speaks to them in (FlowLocalization). Normally detected from what
            // they write; set here when the detector got it wrong, and then
            // never overwritten by it. Null clears it, so the next flow
            // message detects again.
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);

        if (array_key_exists('language', $validated)) {
            $language = $validated['language'] === null ? null : FlowLanguages::normalize($validated['language']);

            if ($validated['language'] !== null && $language === null) {
                throw ValidationException::withMessages(['language' => 'This is not a language code.']);
            }

            $validated['language'] = $language;
            $validated['language_source'] = $language === null ? null : FlowLocalization::SOURCE_MANUAL;
        }

        $contact = Contact::query()->visibleTo($request->user())->findOrFail($id);

        if (array_key_exists('name', $validated)) {
            $validated['name_locked'] = true;
        }

        if (array_key_exists('broadcast_opted_out', $validated)) {
            $validated['broadcast_opted_out_at'] = $validated['broadcast_opted_out'] ? now() : null;
            unset($validated['broadcast_opted_out']);
        }

        $contact->update($validated);

        // The contact is one identity of a person; their name is the
        // customer's, and every other identity of theirs takes it too.
        if (array_key_exists('name', $validated)) {
            app(CustomerService::class)->renameFromContact($contact, $request->user());
        }

        return response()->json([
            'message' => 'Contact updated successfully',
            'contact' => new ContactResource($contact),
        ]);
    }

    /**
     * Replace the tags carried by the person themselves.
     *
     * A sync, like the conversation endpoint it mirrors: whatever is sent
     * becomes the set. Two differences from that one, both on purpose.
     *
     * There is no status gate. A conversation's tags may only be changed while
     * it is Active, which is right for something that describes that thread —
     * but these outlive every thread, and the moment somebody most wants to
     * mark a customer "VIP" is often while reading a conversation that is
     * already resolved.
     *
     * There is no assignee gate either. Conversation tags are gated on being
     * the agent handling it; a contact outlives whoever happens to be answering
     * them today, so it is enough to be able to see them (ContactAccess), the
     * same as renaming them.
     */
    public function syncTags(Request $request, $id, ContactTags $contactTags)
    {
        $validated = $request->validate([
            'tags' => ['present', 'array'],
            'tags.*' => ['integer'],
        ]);

        $contact = Contact::query()->visibleTo($request->user())->findOrFail($id);

        $contactTags->sync($contact, $validated['tags']);

        return response()->json([
            'message' => 'Contact tags updated',
            'contact' => new ContactResource($contact),
        ]);
    }
}
