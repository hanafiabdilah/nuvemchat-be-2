<?php

namespace App\Http\Controllers\Api;

use App\Enums\Broadcast\AddressType;
use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status;
use App\Enums\Gallery\AssetType;
use App\Enums\Message\SenderType;
use App\Events\AgentTyping;
use App\Events\ConversationTakenOver;
use App\Events\ConversationTransferred;
use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Exceptions\ChannelCapabilityException;
use App\Exceptions\ConnectionException;
use App\Exceptions\UpstreamServiceException;
use App\Exceptions\UserFacingException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Jobs\SendReadReceipt;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tag;
use App\Observers\ConversationObserver;
use App\Services\AutomatedMessageService;
use App\Services\Conversation\ConversationReopen;
use App\Services\Conversation\ConversationResolver;
use App\Services\Conversation\OutboundConversationResolver;
use App\Services\Conversation\SystemMessage;
use App\Services\Gallery\GalleryMediaResolver;
use App\Services\Gallery\GalleryStorage;
use App\Services\Media\MediaStorage;
use App\Services\Email\EmailHtml;
use App\Services\Message\Handlers\EmailHandler;
use App\Services\Message\ComposerVideo;
use App\Services\Message\MessageService;
use App\Services\Message\StagedVideoUploads;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    /**
     * Codes for the notes an assignment change writes into the thread. The SPA
     * matches these to render the note in the reader's language; the stored
     * English body is its fallback (see lib/infoMessage.ts).
     */
    public const INFO_TRANSFERRED = 'conversation_transferred';

    public const INFO_TAKEN_OVER = 'conversation_taken_over';

    public const INFO_ASSIGNED = 'conversation_assigned';

    public const INFO_EXCLUSIVE_ON = 'conversation_exclusive_on';

    public const INFO_EXCLUSIVE_OFF = 'conversation_exclusive_off';

    /**
     * English fallbacks for a refused reopen. The SPA words every one of these
     * from the `code` beside them (lib/reopenWindow.ts); these are what an API
     * caller reads.
     */
    private const REOPEN_REFUSALS = [
        ConversationReopen::BLOCKED_CHANNEL => 'This conversation has no assignee to return it to.',
        ConversationReopen::BLOCKED_NOT_RESOLVED => 'This conversation is not resolved.',
        ConversationReopen::BLOCKED_WINDOW_CLOSED => 'The reply window of this channel has closed, so this conversation cannot be reopened.',
        ConversationReopen::BLOCKED_ALREADY_OPEN => 'This contact already has an open conversation on this connection.',
        ConversationReopen::BLOCKED_NOT_LATEST => 'Only the latest conversation with this contact can be reopened.',
    ];

    /**
     * Cache key prefix for the per-conversation gate on forwarding "typing" to
     * the channel. Holds nothing but its own expiry — the window is the value.
     */
    private const TYPING_FORWARD_KEY = 'typing-fwd:';

    public function index(Request $request)
    {
        // Parsed, not passed through as the ISO-8601 string the client sends: the
        // bound value has to be in the driver's own datetime format, or the
        // comparison below is a plain text comparison that never matches.
        $since = rescue(
            fn () => filled($request->input('since')) ? Carbon::parse($request->input('since')) : null,
            null,
            report: false,
        );
        $before = $request->input('before');
        $connectionId = $request->input('connection_id');
        $limit = (int) $request->input('limit', 100);
        $limit = max(1, min($limit, 500));

        // `order=recent`: the threads that last heard something, newest first.
        // It answers one question only — "what does a browser that holds
        // nothing need on screen right now" — so it returns a single page and
        // no cursor. The rest of the history is walked by id, below: id never
        // changes, while last_message_at moves every time a message lands, and
        // a cursor on a moving key skips and repeats rows.
        $recent = $request->input('order') === 'recent';

        // Stamped before the queries run, not after: anything that changes while
        // this request is being served then falls after the cursor and is picked
        // up by the next delta (a re-sent row is harmless — the client upserts).
        $serverTime = now()->toIso8601String();

        // Eager-load everything ConversationResource touches (incl. the nested
        // MessageResource on last_message) — without this a 500-row sync page
        // explodes into thousands of lazy queries.
        //
        // Both message relations, because `last_message` resolves through both:
        // the preview skips system notes, and `lastInfoMessage` draws the row
        // for a thread that has nothing but notes (a missed call opens one).
        // Left out, exactly those rows would lazy-load one at a time.
        $messageRelations = MessageController::RELATIONS;

        // `contact.tags` alongside `tags`: two different sets on the same row.
        // The conversation's own tags describe this thread, the contact's
        // describe the person and ride along on every thread they open — and
        // ContactResource emits them either way, so leaving the load out here
        // would turn one query into one per row.
        //
        // Not added to $messageRelations above, deliberately: MessageResource
        // builds its sender and reaction payloads by hand rather than through
        // ContactResource, so nothing there would ever read them.
        // `contact.openReservations.tenant` for the same reason: the inbox
        // marker ContactResource draws on every row.
        $with = ['contact.tags', 'contact.openReservations.tenant', 'tags', 'agent', 'flowState.currentNode'];

        foreach (['lastMessage', 'lastInfoMessage'] as $message) {
            foreach ($messageRelations as $nested) {
                $with[] = "{$message}.{$nested}";
            }
        }

        $query = Conversation::with($with)
            ->withCount(['messages as unread_count' => function ($q) {
                $q->where('sender_type', SenderType::Incoming)->whereNull('read_at');
            }, 'notes'])
            ->visibleTo(Auth::user())
            // Skip conversations with no message yet (e.g. a Live Chat Widget session
            // that was opened but the visitor never typed) — they would otherwise show
            // as empty rows with a null "1970" date in the list.
            ->whereHas('messages')
            // Removed groups stay on disk (restoring brings their history back)
            // but never appear in the panel. Written as "doesn't have a removed
            // contact" so conversations without a contact are unaffected.
            ->whereDoesntHave('contact', function ($q) {
                $q->whereNotNull('group_removed_at');
            });

        if ($recent) {
            $query->orderBy('last_message_at', 'DESC')->orderBy('id', 'DESC');
            // A single page by definition — see $recent above.
            $before = null;
        } else {
            // Ordered by id (not last_message_at) so the `before` cursor is a plain
            // unique key — the client sorts by lastMessageAt locally from IndexedDB.
            $query->orderBy('id', 'DESC');
        }

        // Delta sync: only conversations touched since the last sync.
        if ($since !== null) {
            $query->where('updated_at', '>', $since);
        }

        // Optional: restrict to one connection. The client uses this to pull
        // the full history of a connection it was just granted access to,
        // without resetting the delta cursor it holds for the others.
        if (filled($connectionId)) {
            $query->where('connection_id', $connectionId);
        }

        // Cursor pagination. Client walks backwards by passing `before` =
        // smallest id it already holds, until has_more is false.
        if ($before !== null && $before !== '') {
            $query->where('id', '<', $before);
        }

        // Fetch one extra row to detect whether more conversations remain.
        $conversations = $query->limit($limit + 1)->get();
        $hasMore = $conversations->count() > $limit;
        $conversations = $conversations->take($limit);

        return response()->json([
            'data' => ConversationResource::collection($conversations),
            'removed_ids' => $this->removedGroupConversationIds($before),
            // The connections this user may hold locally, so the client can
            // drop the cache of any it no longer has. Sent on the first page
            // only, like removed_ids, and for the same reason: it is a
            // convergence statement about the whole cache, not a delta.
            'connection_ids' => $this->accessibleConnectionIds($before),
            'has_more' => $hasMore,
            // Never a cursor on the recency page: last_message_at is not a key
            // a walk can resume from.
            'next_before' => $hasMore && ! $recent ? $conversations->last()?->id : null,
            'server_time' => $serverTime,
        ]);
    }

    /**
     * Every connection id this user is allowed to see, whether or not it has
     * any conversations.
     *
     * The client mirrors messages into IndexedDB, and IndexedDB survives having
     * access taken away — so revocation has to be an instruction the server
     * sends, not something the client is trusted to infer from an absence of
     * rows. Anything outside this list gets purged locally.
     *
     * @return array<int, string>|null null on later pages (nothing to apply)
     */
    private function accessibleConnectionIds(?string $before): ?array
    {
        if ($before !== null && $before !== '') {
            return null;
        }

        $user = Auth::user();

        $ids = $user->canAccessAllConnections()
            ? $user->tenant->connections()->pluck('id')->all()
            : $user->accessibleConnectionIds();

        return array_map('strval', $ids);
    }

    /**
     * Conversations the client must drop: they belong to a group that was removed
     * from the inbox.
     *
     * The rows stay on disk (restoring brings the history back), so the delta
     * above — which only ever adds — can never tell a client about a removal.
     * The live `group-removed` event does that for whoever is connected at the
     * time; this is how everyone else finds out. Without it a panel that was
     * closed during the removal keeps the dead thread forever, since IndexedDB
     * survives the reload and the next sync only adds to it.
     *
     * Deliberately NOT filtered by the `since` cursor: this is the complete list
     * of what must not be in the panel, so a client converges on it no matter how
     * far its own bookkeeping has drifted — including one that synced straight
     * past a removal before this existed. It stays small (it is bounded by the
     * groups a tenant has removed, which is a handful), and the client applies it
     * to rows it mostly doesn't have, which costs nothing.
     *
     * @return array<int, string>
     */
    private function removedGroupConversationIds(?string $before): array
    {
        // Only on the first page — the client applies these once per sync, after
        // every page has landed.
        if ($before !== null && $before !== '') {
            return [];
        }

        return Conversation::query()
            ->visibleTo(Auth::user())
            ->whereHas('contact', function ($q) {
                $q->whereNotNull('group_removed_at');
            })
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'contact_id' => 'required|integer|exists:contacts,id',
            'connection_id' => 'required|integer|exists:connections,id',
            'message' => 'required|string|max:5000',
        ]);

        // A contact this person may see (tenant included).
        $contact = Contact::query()->visibleTo(Auth::user())->findOrFail($validated['contact_id']);

        // Verify connection belongs to the same tenant
        $connection = Connection::where('id', $validated['connection_id'])
            ->where('tenant_id', Auth::user()->tenant_id)
            ->firstOrFail();

        if (! Auth::user()->canAccessConnection($connection)) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        // Channels where only the customer can open a conversation. Sending
        // first is refused outright rather than left to the session-window
        // guard: even inside an open window this endpoint would be starting a
        // second thread on a channel that never grants the business the first
        // word. WhatsApp Official re-engages through an approved template
        // instead (POST /api/templates/send).
        if (! $connection->channel->canStartConversation()) {
            return response()->json([
                'message' => 'This channel does not allow starting a conversation — the customer has to message first.',
                'code' => 'channel_cannot_start_conversation',
            ], 422);
        }

        // Check if an open conversation (active / pending / AI-handling) already exists
        $existingConversation = Conversation::where('contact_id', $contact->id)
            ->where('connection_id', $connection->id)
            ->whereIn('status', [Status::Active, Status::Pending, Status::AiHandling])
            ->first();

        if ($existingConversation) {
            return response()->json([
                'message' => 'Active conversation already exists for this contact and connection',
                'data' => new ConversationResource($existingConversation->load('contact')),
            ], 409);
        }

        // Get last conversation to retrieve external_id
        $lastConversation = Conversation::where('contact_id', $contact->id)
            ->where('connection_id', $connection->id)
            ->orderBy('created_at', 'DESC')
            ->first();

        // Determine external_id based on channel
        $externalId = null;

        if ($lastConversation) {
            // Use external_id from last conversation
            $externalId = $lastConversation->external_id;
        } else {
            // No previous conversation - handle based on channel
            if ($connection->channel === Channel::WhatsappApiway) {
                // For API Way, use contact's external_id (phone number)
                $externalId = $contact->external_id;
            } else {
                // For other channels, we need a previous conversation
                return response()->json([
                    'message' => 'No previous conversation found for this contact and connection. Cannot create new conversation without external_id reference.',
                ], 400);
            }
        }

        try {
            // Create new conversation
            $conversation = Conversation::create([
                'contact_id' => $contact->id,
                'connection_id' => $connection->id,
                'external_id' => $externalId,
                'user_id' => Auth::id(),
                'status' => Status::Active,
                'last_message_at' => now(),
            ]);

            // Send the message
            $messageService = new MessageService;
            $message = $messageService->sendMessage($conversation, [
                'message' => $validated['message'],
            ]);

            $message?->update(['sent_by_user_id' => Auth::id()]);

            // Broadcast events
            broadcast(new MessageReceived($message));
            broadcast(new ConversationUpdated($conversation->load('contact')));

            return response()->json([
                'message' => 'Conversation created and message sent successfully',
                'data' => new ConversationResource($conversation->load('contact')),
                'message' => new MessageResource($message),
            ], 201);
        } catch (ValidationException $th) {
            throw $th;
        } catch (\Throwable $th) {
            Log::error('ConversationController: Failed to create conversation or send message', [
                'contact_id' => $contact->id,
                'connection_id' => $connection->id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to create conversation or send message',
            ], 500);
        }
    }

    /**
     * Compose and send a brand-new e-mail (no existing conversation). Creates
     * (or reuses) the recipient contact, opens an Active conversation on the
     * e-mail connection, sends via SMTP and stores the outgoing message. The
     * e-mail inbox has no accept step, so the conversation starts Active.
     */
    public function composeEmail(Request $request)
    {
        $validated = $request->validate([
            'connection_id' => ['required', 'integer'],
            'to' => ['required', 'email'],
            // Who the address belongs to, when the dashboard knows (a CRM
            // customer picked from the recipient search). Without it the new
            // contact is named after its own address.
            'name' => ['nullable', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['required_without_all:attachments,html,gallery_attachments', 'nullable', 'string'],
            'html' => ['nullable', 'string', 'max:'.EmailHtml::MAX_LENGTH],
            // `editor` (the visual editor, the default) or `html`: a document
            // the person wrote or uploaded, cleaned by a wider set of rules.
            'html_format' => ['nullable', Rule::in(EmailHtml::FORMATS)],
            'attachments' => ['nullable', 'array', 'max:20'],
            'attachments.*' => ['file', 'max:25600'],
            // Gallery files (a template's presentation), attached by reference.
            'gallery_attachments' => ['nullable', 'array', 'max:'.EmailHandler::MAX_GALLERY_ATTACHMENTS],
            'gallery_attachments.*' => ['integer'],
        ]);

        $connection = Connection::where('id', $validated['connection_id'])
            ->where('tenant_id', Auth::user()->tenant_id)
            ->where('channel', Channel::Email)
            ->firstOrFail();

        if (! Auth::user()->canAccessConnection($connection)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($connection->status !== ConnectionStatus::Active) {
            return response()->json(['message' => 'Connection is not active'], 400);
        }

        $this->refuseIfStorageFull($request);

        $subject = trim((string) ($validated['subject'] ?? ''));

        return $this->sendIntoEmailThread(
            $connection,
            $validated['to'],
            $subject === '' ? '(no subject)' : $subject,
            fn (Conversation $conversation, string $subject) => (new EmailHandler)->sendNewEmail(
                $conversation,
                $subject,
                (string) ($validated['message'] ?? ''),
                $request->file('attachments', []),
                $validated['html'] ?? null,
                $validated['gallery_attachments'] ?? [],
                $validated['html_format'] ?? EmailHtml::FORMAT_EDITOR,
            ),
            trim((string) ($validated['name'] ?? '')) ?: null,
        );
    }

    /**
     * Forward an e-mail of this thread (received or sent) to a new recipient,
     * with its attachments. The forward opens — or continues — its own thread
     * with that recipient, exactly like a composed mail; see
     * EmailHandler::forwardEmail for what travels.
     *
     * skip_attachments: positions in the original's attachment list to leave
     * out. connection_id: the mailbox it leaves from, default the original's.
     */
    public function forwardEmail(Request $request, int $id, int $message_id)
    {
        $source = Conversation::readableBy(Auth::user())->with('connection')->findOrFail($id);

        if (! $source->isAccessibleBy(Auth::user())) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $original = $source->messages()->findOrFail($message_id);

        if (! is_array($original->meta['email'] ?? null)) {
            return response()->json(['message' => 'Only e-mails can be forwarded.', 'code' => 'not_an_email'], 422);
        }

        $validated = $request->validate([
            'connection_id' => ['nullable', 'integer'],
            'to' => ['required', 'email'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
            'skip_attachments' => ['nullable', 'array'],
            'skip_attachments.*' => ['integer', 'min:0'],
            'attachments' => ['nullable', 'array', 'max:20'],
            'attachments.*' => ['file', 'max:25600'],
        ]);

        $connection = Connection::where('id', $validated['connection_id'] ?? $source->connection_id)
            ->where('tenant_id', Auth::user()->tenant_id)
            ->where('channel', Channel::Email)
            ->firstOrFail();

        if (! Auth::user()->canAccessConnection($connection)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($connection->status !== ConnectionStatus::Active) {
            return response()->json(['message' => 'Connection is not active'], 400);
        }

        $skip = array_map('intval', $validated['skip_attachments'] ?? []);

        // The forward stores its own copy of every file it carries.
        $this->refuseIfStorageFull($request, $this->forwardedBytes($original, $skip));

        $subject = trim((string) ($validated['subject'] ?? ''))
            ?: EmailHandler::forwardSubject($original->meta['email']['subject'] ?? null);

        return $this->sendIntoEmailThread(
            $connection,
            $validated['to'],
            $subject,
            fn (Conversation $conversation, string $subject) => (new EmailHandler)->forwardEmail(
                $conversation,
                $original,
                $subject,
                (string) ($validated['message'] ?? ''),
                $skip,
                $request->file('attachments', []),
            ),
        );
    }

    /** @param  array<int, int>  $skip */
    private function forwardedBytes(Message $original, array $skip): int
    {
        $bytes = 0;

        foreach ((array) ($original->meta['email']['attachments'] ?? []) as $index => $attachment) {
            $path = is_array($attachment) ? ($attachment['path'] ?? null) : null;

            if (in_array((int) $index, $skip, true) || ! is_string($path) || $path === '') {
                continue;
            }

            try {
                $bytes += (int) MediaStorage::disk()->size($path);
            } catch (\Throwable) {
                // A missing file is refused, with its name, by the handler.
            }
        }

        return $bytes;
    }

    /**
     * Send a new mail (composed or forwarded) to $to, in the open thread with
     * that recipient and subject or a new one. A failed send leaves no empty
     * thread behind — but never deletes one that was merely reused.
     *
     * @param  \Closure(Conversation, string): Message  $send
     */
    private function sendIntoEmailThread(Connection $connection, string $to, string $subject, \Closure $send, ?string $name = null)
    {
        $recipient = strtolower(trim($to));
        $contact = Contact::createFromExternalData($connection, $recipient, $name ?? $recipient);

        // Reuse an open thread with the same recipient+subject instead of always
        // creating a new one — composing twice must not fork the conversation
        // (the inbound sync threads replies into a single external_id too). The
        // resolver owns that key; see OutboundConversationResolver.
        $resolved = (new OutboundConversationResolver)->resolve($connection, $contact, emailSubject: $subject);

        $conversation = $resolved->conversation;

        try {
            $message = $send($conversation, $subject);
        } catch (\Throwable $th) {
            if ($resolved->wasCreated) {
                $conversation->delete();
            }

            if ($th instanceof ValidationException) {
                throw $th;
            }
            if ($th instanceof ConnectionException) {
                $status = $th->getHttpStatusCode() ?: 502;

                return response()->json(['message' => $th->getMessage()], $status);
            }

            Log::error('ConversationController: Failed to send email', [
                'connection_id' => $connection->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json(['message' => 'Failed to send email'], 500);
        }

        $message->update(['sent_by_user_id' => Auth::id()]);

        broadcast(new MessageReceived($message));
        broadcast(new ConversationUpdated($conversation->load('contact')));

        return response()->json([
            'data' => new ConversationResource($conversation->load('contact')),
            'sent_message' => new MessageResource($message),
        ], 201);
    }

    public function show(int $id)
    {
        $conversation = Conversation::with('contact')->visibleTo(Auth::user())->findOrFail($id);

        return response()->json([
            'data' => $conversation->toResource(ConversationResource::class),
        ]);
    }

    /**
     * The members of a group conversation, for the contact-details panel.
     *
     * Sourced from conversation_participants, which records everyone who has
     * sent a message here — silent members are therefore absent. That is a
     * deliberate trade: it behaves identically on every channel and costs no
     * external call, whereas only WhatsApp exposes a real roster endpoint.
     *
     * Served on its own route rather than folded into ConversationResource so
     * a 500-row sync page doesn't drag every group's membership with it.
     */
    public function participants(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isGroup()) {
            return response()->json(['data' => []]);
        }

        $participants = $conversation->participants()
            // ContactResource always serializes tags and the reservation
            // marker; without the loads this is one query per member.
            ->with(['tags', 'openReservations.tenant'])
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => ContactResource::collection($participants),
        ]);
    }

    /**
     * Return the {{variable}} tokens available for a conversation, so the chat
     * composer can live-resolve them. Includes the flow's collected variables
     * (state_data, internal underscore-prefixed keys excluded) plus a few
     * contact/conversation fields, keyed to match the flow template convention
     * (bare key = flow variable; contact.*, conversation.*).
     */
    public function variables(int $id)
    {
        $conversation = Conversation::with(['contact', 'connection'])->visibleTo(Auth::user())->findOrFail($id);

        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        // Latest flow run for this conversation (state is preserved after it ends).
        $flowState = $conversation->flowState()->latest('id')->first();

        $variables = collect($flowState?->state_data ?? [])
            ->reject(fn ($value, $key) => str_starts_with((string) $key, '_'))
            ->map(fn ($value) => is_array($value) ? json_encode($value) : $value)
            ->all();

        $contact = $conversation->contact;
        $channel = $conversation->connection?->channel;

        $variables['contact.name'] = $contact?->name;
        $variables['contact.username'] = $contact?->username;
        // A phone number only where the channel addresses people by one. The
        // external id is an e-mail address on e-mail, a platform id on
        // Telegram/Discord/Instagram and a group JID on a WhatsApp group —
        // none of which is something to send a customer as "your number".
        // Left out (and so sent empty) rather than filled with the wrong thing.
        $variables['contact.phone'] = $contact
            && ! $contact->is_group
            && $channel instanceof Channel
            && $channel->broadcastAddressType() === AddressType::Phone
                ? $contact->external_id
                : null;
        // The raw enum value; the composer puts it in words (the inbox's own
        // status labels) — this API has no language to pick them in.
        $variables['conversation.status'] = $conversation->status?->value;
        // The composing agent — mirrors {{agent_name}} in accept/closing messages.
        $variables['agent_name'] = Auth::user()->name;

        // Drop null-valued fields so the composer only offers resolvable tokens.
        $variables = collect($variables)->reject(fn ($value) => $value === null)->all();

        return response()->json(['data' => $variables]);
    }

    /**
     * One thread's history, newest first, one page at a time.
     *
     * Until this was routed, the chat panel read threads out of IndexedDB and
     * nothing else — filled by a background pass that walked the *entire*
     * accessible message history into every agent's browser. That had two
     * costs that were not worth what they bought: it is the reason a first
     * login hammers this API for thousands of pages, and a thread the walk had
     * not reached yet simply opened half-empty, with nothing on screen saying
     * so.
     *
     * Cursor, not offset: the client walks backwards with `before` = the
     * smallest id it holds, exactly like the two sync endpoints. The previous
     * version of this method returned the whole thread in one response, which
     * only moved the explosion — a group with 200k messages is one request
     * either way.
     *
     * `visibleTo` and not `isAccessibleBy`: reading a thread is gated on
     * connection access alone. isAccessibleBy governs acting *in* one, and the
     * threads worth reading are often the unassigned ones sitting in a queue.
     */
    public function messages(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->with(['connection', 'agent'])->findOrFail($id);

        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        $limit = (int) $request->input('limit', 50);
        $limit = max(1, min($limit, 200));
        $before = $request->input('before');

        $query = $conversation->messages()
            ->with(MessageController::RELATIONS)
            ->orderBy('id', 'DESC');

        if ($before !== null && $before !== '') {
            $query->where('id', '<', $before);
        }

        // One extra row to tell "that is the whole thread" from "there is more
        // above" — without it the panel cannot know whether to keep offering
        // to scroll further back.
        $messages = $query->limit($limit + 1)->get();
        $hasMore = $messages->count() > $limit;
        $messages = $messages->take($limit);

        return response()->json([
            'data' => MessageResource::collection($messages),
            'has_more' => $hasMore,
            'next_before' => $hasMore ? $messages->last()?->id : null,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Raw HTML body of an inbound e-mail. Stored on disk by
     * EmailInboxSynchronizer (too large for broadcasts/IndexedDB) and pulled
     * on demand when the reading pane opens. The SPA sanitizes it before
     * rendering — this returns the message exactly as received.
     */
    public function emailHtml(int $id, int $message_id)
    {
        $conversation = Conversation::readableBy(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $message = $conversation->messages()->findOrFail($message_id);
        $path = $message->meta['email']['html_path'] ?? null;

        if (! $path || ! MediaStorage::disk()->exists($path)) {
            return response()->json(['message' => 'This message has no HTML body'], 404);
        }

        return response()->json([
            'html' => MediaStorage::disk()->get($path),
        ]);
    }

    public function sendInteractive(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json(['message' => 'Conversation is not active'], 400);
        }

        try {
            $message = (new MessageService)->sendInteractive($conversation, $request->all());

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send interactive message', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar a mensagem com botões. Tente novamente em instantes.',
            ], 500);
        }
    }

    /**
     * How many of the messages just read are named to the channel. Only the
     * newest actually matters everywhere but e-mail — WhatsApp and Meta carry a
     * single watermark that settles everything before it — so this is a bound on
     * the queue payload, not on the receipt: a thread nobody opened for a month
     * would otherwise put thousands of ids into one job row to flag mail that
     * the agent is, at best, skimming.
     */
    private const READ_RECEIPT_MAX_MESSAGES = 200;

    public function read(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->with(['connection', 'agent'])->findOrFail($id);

        // Marking read also tells the customer (blue ticks) — not something
        // a person who may not open the thread gets to do.
        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        // Read before the update, or there is nothing left to name: the channel
        // has to be told *which* messages turned read, and one statement later
        // they are indistinguishable from every message read last week.
        $unreadIds = $conversation->messages()
            ->where('sender_type', SenderType::Incoming)
            ->whereNull('read_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $conversation->messages()->where('sender_type', SenderType::Incoming)->whereNull('read_at')->update(['read_at' => now()]);
        broadcast(new ConversationUpdated($conversation));

        // The other half of "read": until now this only moved a badge on our
        // side, while the person who wrote the message kept looking at a single
        // grey tick. Queued because an agent must not wait on Meta (or on an
        // IMAP login) to open a thread, and skipped outright where the channel
        // has no way to hear it — a Telegram bot, Discord, TikTok.
        if ($unreadIds !== [] && $conversation->connection?->channel->supportsReadReceipt()) {
            SendReadReceipt::dispatch(
                $conversation,
                array_slice($unreadIds, -self::READ_RECEIPT_MAX_MESSAGES)
            );
        }

        return response()->json([
            'message' => 'Conversation marked as read',
        ]);
    }

    /**
     * Someone is writing in this thread. Called by the composer on a timer
     * while an agent types, and once with `state=paused` when they stop.
     *
     * It says so twice, to two different audiences:
     *
     *  - to the customer, over the channel (MessageService::sendTyping). The
     *    channels that cannot hear it — TikTok, e-mail — are a silent no-op
     *    rather than an error, because the composer calls this blind and an
     *    agent must never see a failure for a decoration. The response is
     *    always 200 for the same reason.
     *  - to the other agents, over the connection's realtime channel. Nobody
     *    on this side of the glass used to hear anything, which is how two
     *    agents end up writing the same reply to the same thread.
     *
     * The two run on different clocks, so the pacing moved here from the
     * client. The composer now calls every few seconds — fast enough for the
     * agent-facing signal to look live — and the forward to the channel is
     * throttled back to that channel's own refresh interval, so no platform
     * sees more traffic than it did before.
     */
    public function typing(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $typing = $request->input('state', 'composing') !== 'paused';
        $user = Auth::user();
        $connection = $conversation->connection;

        if ($connection) {
            broadcast(new AgentTyping(
                conversationId: (int) $conversation->id,
                connectionId: (int) $connection->id,
                tenantId: (int) $connection->tenant_id,
                userId: (int) $user->id,
                userName: (string) $user->name,
                typing: $typing,
                ttl: (int) config('live.typing_ttl_seconds', 8),
            ));

            $interval = $connection->channel->typingRefreshSeconds();

            // `paused` always goes through, and is the reason the gate is
            // shaped this way rather than as a plain rate limit: API Way's
            // `composing` has no timeout of its own, so a withdrawal that gets
            // swallowed leaves the customer watching a phantom agent type
            // forever. Cache::add is the throttle — it fails while a previous
            // forward is still inside the channel's own refresh window.
            if ($interval !== null
                && (! $typing || Cache::add(self::TYPING_FORWARD_KEY.$conversation->id, true, max(1, $interval - 1)))) {
                (new MessageService)->sendTyping($conversation, $typing);

                if (! $typing) {
                    // Let the next keystroke light the channel up immediately
                    // instead of waiting out a window nobody is inside.
                    Cache::forget(self::TYPING_FORWARD_KEY.$conversation->id);
                }
            }
        }

        return response()->json(['message' => 'ok']);
    }

    public function sendMessage(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->refuseIfStorageFull($request);

        $messageService = new MessageService;

        try {
            $message = $messageService->sendMessage($conversation, $request->all());

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            // MessageService translated it; this only picks the status it chose.
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (ConnectionException $th) {
            $status = $th->getHttpStatusCode();

            if (in_array($status, [401, 419], true)) {
                $status = 502;
            }

            return response()->json([
                'message' => $th->getMessage(),
            ], $status);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send message', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar a mensagem. Tente novamente em instantes.',
            ], 500);
        }
    }

    public function sendImage(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->refuseIfStorageFull($request);

        // A file picked from the library arrives as an id, not a URL: the
        // ownership check and the URL signing both belong on this side. See
        // GalleryMediaResolver.
        $data = app(GalleryMediaResolver::class)->apply(
            $request->all(),
            $request->user()->tenant,
            AssetType::Image,
        );

        $messageService = new MessageService;

        try {
            $message = $messageService->sendImage($conversation, $data);

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            // Already our own words, already logged with a reference.
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send image', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar a imagem. Tente novamente em instantes.',
            ], 500);
        }
    }

    public function sendAudio(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->refuseIfStorageFull($request);

        // A file picked from the library arrives as an id, not a URL: the
        // ownership check and the URL signing both belong on this side. See
        // GalleryMediaResolver.
        $data = app(GalleryMediaResolver::class)->apply(
            $request->all(),
            $request->user()->tenant,
            AssetType::Audio,
        );

        $messageService = new MessageService;

        try {
            $message = $messageService->sendAudio($conversation, $data);

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            // Already our own words, already logged with a reference.
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (UserFacingException $th) {
            // The audio converter's refusal names the formats that do work, and
            // that sentence is the whole value of it. The catch-all below would
            // replace it with "tente novamente em instantes" — advice to repeat
            // an attempt that fails identically.
            return $th->toResponse();
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send audio', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar o áudio. Tente novamente em instantes.',
            ], 500);
        }
    }

    /**
     * One piece of a video the composer is uploading for this thread.
     *
     * Videos go up to `media.video.max_upload_mb` (200 MB) — more than PHP
     * takes in one request — so they arrive in 8 MB pieces (ChunkedUpload).
     * The last piece answers with an `upload_token` that send-video names
     * instead of the file. See ComposerVideo.
     */
    public function uploadVideoChunk(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->with('connection')->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $piece = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
            'index' => ['required', 'integer', 'min:0'],
            'total' => ['required', 'integer', 'min:1', 'max:100000'],
            'size' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'chunk' => ['required', 'file', 'max:'.(intdiv(\App\Services\Media\ChunkedUpload::CHUNK_BYTES, 1024) + 64)],
        ]);

        // Before the first byte, against the whole video: no point carrying
        // 200 MB up to be told at the end that there was never room for it.
        if ((int) $piece['index'] === 0) {
            app(GalleryStorage::class)->assertCanUpload($request->user()->tenant, (int) $piece['size']);
        }

        $result = app(ComposerVideo::class)->receivePiece($conversation, $request->user(), $piece, $request->file('chunk'));

        return response()->json(['data' => $result], $result['done'] ? 201 : 200);
    }

    public function sendVideo(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->refuseIfStorageFull($request);

        // Bigger than this channel takes: compressed and sent from the queue,
        // and the composer keeps a "being prepared" bubble until then. See
        // ComposerVideo and SendCompressedVideo.
        $prepared = app(ComposerVideo::class)->prepare($conversation, $request->user(), $request);

        if ($prepared['queued']) {
            return response()->json([
                'message' => 'O vídeo está sendo otimizado para este canal e será enviado em instantes.',
                'data' => [
                    'status' => 'processing',
                    'client_ref' => $prepared['client_ref'],
                    'original_bytes' => $prepared['original_bytes'],
                    'limit_bytes' => $prepared['limit_bytes'],
                ],
            ], 202);
        }

        // A file picked from the library arrives as an id, not a URL: the
        // ownership check and the URL signing both belong on this side. See
        // GalleryMediaResolver.
        $data = app(GalleryMediaResolver::class)->apply(
            $prepared['data'],
            $request->user()->tenant,
            AssetType::Video,
        );

        $messageService = new MessageService;

        try {
            $message = $messageService->sendVideo($conversation, $data);

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            // Already our own words, already logged with a reference.
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send video', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar o vídeo. Tente novamente em instantes.',
            ], 500);
        } finally {
            // A video that came in pieces and fitted: the channel has its copy
            // (or refused it), and the staged one is not needed either way.
            if ($prepared['staged_path']) {
                StagedVideoUploads::delete($prepared['staged_path']);
            }
        }
    }

    public function sendDocument(Request $request, int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->refuseIfStorageFull($request);

        // A file picked from the library arrives as an id, not a URL: the
        // ownership check and the URL signing both belong on this side. See
        // GalleryMediaResolver.
        $data = app(GalleryMediaResolver::class)->apply(
            $request->all(),
            $request->user()->tenant,
            AssetType::Document,
        );

        $messageService = new MessageService;

        try {
            $message = $messageService->sendDocument($conversation, $data);

            $message?->update(['sent_by_user_id' => Auth::id()]);

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($message));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            // Already our own words, already logged with a reference.
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to send document', [
                'conversation_id' => $conversation->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível enviar o documento. Tente novamente em instantes.',
            ], 500);
        }
    }

    /**
     * Refuse a send whose files do not fit in the workspace's storage.
     *
     * What an agent attaches is stored as message media and listed in the
     * gallery, where it counts against the quota (Nov 2026) — so it is refused
     * here, before the channel is called, with the same 422
     * `storage_quota_exceeded` every other upload answers, and the dashboard
     * turns that into the "upgrade the plan or add storage" dialog.
     *
     * Only uploaded files: a file picked from the gallery (`gallery_asset_id`)
     * or a `media_url` adds nothing to what the workspace stores.
     *
     * @throws \App\Exceptions\Media\StorageQuotaExceededException
     */
    private function refuseIfStorageFull(Request $request, int $extraBytes = 0): void
    {
        $bytes = $extraBytes;

        foreach (Arr::flatten($request->allFiles()) as $file) {
            if ($file instanceof UploadedFile) {
                $bytes += (int) $file->getSize();
            }
        }

        if ($bytes > 0) {
            app(GalleryStorage::class)->assertCanUpload($request->user()->tenant, $bytes);
        }
    }

    public function accept(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->with(['connection', 'agent'])->findOrFail($id);

        // An exclusive thread back in the queue (its handler was removed) is
        // the owners' to place: accepting it would open its history to
        // whoever clicked first.
        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        // An agent can pick up a conversation from the unassigned Pending queue
        // or take it over from the AI while it is being handled.
        if (in_array($conversation->status, [Status::Pending, Status::AiHandling], true)
            && $this->applyAccept($conversation)) {
            return response()->json([
                'message' => 'Conversation accepted',
            ]);
        }

        // Not claimable: either it never was, or a colleague won the race a
        // moment ago (applyAccept re-read their write under the lock). Answer
        // from what the row says now.
        $conversation->refresh();

        // A double click, or a second tab: it is already this agent's, so
        // the request has nothing left to do and nothing to complain about.
        if ($conversation->status === Status::Active && (int) $conversation->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => 'Conversation accepted',
            ]);
        }

        // The common race in a shared queue: a colleague clicked first.
        // A stable code, because the SPA words it for the agent — the
        // English below is only for API callers.
        if ($conversation->status === Status::Active) {
            return response()->json([
                'message' => 'This conversation was already accepted by another agent.',
                'code' => 'conversation_already_accepted',
            ], 409);
        }

        return response()->json([
            'message' => 'Conversation is not pending',
            'code' => 'conversation_not_pending',
        ], 400);
    }

    public function resolve(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $this->applyResolve($conversation);

        return response()->json([
            'message' => 'Conversation resolved',
        ]);
    }

    /**
     * Silence a conversation: it keeps arriving and keeps its unread badge, but
     * raises no toast and plays no sound in anyone's inbox.
     *
     * Deliberately NOT gated on isAccessibleBy: the thread most worth muting is
     * a busy unassigned group, which no agent "owns" yet. Muting destroys
     * nothing and any tenant member can undo it.
     */
    public function mute(int $id)
    {
        return $this->setMuted($id, true);
    }

    public function unmute(int $id)
    {
        return $this->setMuted($id, false);
    }

    /** Hide the thread's content from every agent but its handler and the owners. */
    public function makeExclusive(int $id)
    {
        return $this->setExclusive($id, true);
    }

    public function removeExclusive(int $id)
    {
        return $this->setExclusive($id, false);
    }

    private function setExclusive(int $id, bool $exclusive)
    {
        $actor = Auth::user();
        $conversation = Conversation::visibleTo($actor)->with(['connection', 'agent'])->findOrFail($id);

        if (! $conversation->canBeExclusive()) {
            return response()->json([
                'message' => 'Group and e-mail conversations cannot be made exclusive',
                'code' => 'exclusive_not_supported',
            ], 422);
        }

        // Only someone who may already act on the thread decides who else
        // reads it: its handler, or an owner.
        if (! $conversation->isAccessibleBy($actor)) {
            return response()->json([
                'message' => 'Only the agent handling this conversation can change who sees it',
                'code' => 'not_conversation_agent',
            ], 403);
        }

        if ($conversation->isExclusive() === $exclusive) {
            return response()->json([
                'message' => $exclusive ? 'Conversation is already exclusive' : 'Conversation is not exclusive',
                'data' => new ConversationResource($conversation),
            ]);
        }

        $conversation->forceFill([
            'exclusive_at' => $exclusive ? now() : null,
            'exclusive_by_user_id' => $exclusive ? $actor->id : null,
        ])->save();

        // In the thread, so its readers know when and by whom. Written after
        // the flag flips: switching on, the note already goes to the readers
        // only; switching off, it goes to everybody, who can now read it.
        SystemMessage::info(
            $conversation,
            $exclusive
                ? "{$actor->name} hid this conversation from the other agents."
                : "{$actor->name} made this conversation visible to the other agents again.",
            $exclusive ? self::INFO_EXCLUSIVE_ON : self::INFO_EXCLUSIVE_OFF,
            ['by' => $actor->name],
        );

        Log::info($exclusive ? 'Conversation made exclusive' : 'Conversation exclusivity removed', [
            'conversation_id' => $conversation->id,
            'connection_id' => $conversation->connection_id,
            'actor_id' => $actor->id,
        ]);

        // The other agents' dashboards drop the content they cached from this
        // thread when the masked row arrives (and re-fetch it on open once it
        // is visible again).
        broadcast(new ConversationUpdated($conversation->fresh()->load('contact')));

        return response()->json([
            'message' => $exclusive ? 'Conversation is now exclusive' : 'Conversation is visible to every agent again',
            'data' => new ConversationResource($conversation->fresh()),
        ]);
    }

    /**
     * 403 for a user who may see the row but not read the exclusive thread
     * behind it. Names the handler, because "somebody else has this" is only
     * useful when it says who.
     */
    private function refuseIfExclusive(Conversation $conversation): ?\Illuminate\Http\JsonResponse
    {
        if ($conversation->isReadableBy(Auth::user())) {
            return null;
        }

        return response()->json([
            'message' => 'This conversation is exclusive to the agent handling it',
            'code' => 'conversation_exclusive',
            'agent' => $conversation->agent?->name,
        ], 403);
    }

    private function setMuted(int $id, bool $muted)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        $conversation->update(['muted_at' => $muted ? now() : null]);

        // Every tab and every agent follows the same flag, so the bell in the
        // header flips everywhere at once.
        broadcast(new ConversationUpdated($conversation->fresh()->load('contact')));

        return response()->json([
            'message' => $muted ? 'Conversation muted' : 'Conversation unmuted',
            'data' => new ConversationResource($conversation->fresh()),
        ]);
    }

    /**
     * Agents the current conversation can be transferred to: users of the
     * tenant who can reach this conversation's connection, minus the current
     * assignee. Only someone who can act on the conversation (owner / assignee
     * / email-inbox member) may list them.
     *
     * Filtered by connection access because the alternative is a transfer that
     * silently strands the thread: assigned to someone whose inbox will never
     * show it.
     */
    public function transferTargets(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        $agents = Auth::user()->tenant->users()
            ->active()
            ->where('users.id', '!=', $conversation->user_id)
            ->where(function ($q) use ($conversation) {
                // Owners hold no connection_user rows — they qualify by role.
                $q->whereHas('roles', fn ($r) => $r->where('name', 'owner'))
                    ->orWhereHas('connections', fn ($c) => $c->where('connections.id', $conversation->connection_id));
            })
            ->orderBy('name')
            ->get(['users.id', 'users.name', 'users.email']);

        return response()->json([
            'data' => $agents,
        ]);
    }

    /**
     * Transfer an Active conversation to another agent of the tenant. Allowed
     * for whoever can act on the conversation (owner / current assignee /
     * email-inbox member). Broadcasts ConversationUpdated for state sync plus
     * ConversationTransferred so the receiving agent gets a notification.
     */
    public function transfer(Request $request, int $id)
    {
        $validated = $request->validate([
            'agent_id' => ['required', 'integer'],
        ]);

        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $target = Auth::user()->tenant->users()->find($validated['agent_id']);

        if (! $target) {
            return response()->json([
                'message' => 'Agent not found',
            ], 404);
        }

        if ((int) $conversation->user_id === (int) $target->id) {
            return response()->json([
                'message' => 'Conversation is already assigned to this agent',
            ], 400);
        }

        // Assigning to someone who cannot see the connection would park the
        // thread in an inbox that never renders it.
        if (! $target->canAccessConnection($conversation->connection)) {
            return response()->json([
                'message' => 'That agent does not have access to this connection',
                'code' => 'agent_missing_connection_access',
            ], 422);
        }

        $actor = Auth::user();
        $previousAgentId = $conversation->user_id;

        $conversation->user_id = $target->id;
        $conversation->needs_human = false;
        $conversation->save();

        $conversation->load('agent');

        // The handover is attributed to whoever performed it, not to the former
        // assignee: an owner can move a thread that was never theirs, and
        // naming the wrong person is worse than naming none.
        SystemMessage::info(
            $conversation,
            "{$actor->name} transferred this conversation to {$target->name}.",
            self::INFO_TRANSFERRED,
            ['from' => $actor->name, 'to' => $target->name],
        );

        $this->logAssignmentChange('transferred', $conversation, $previousAgentId, $target->id);

        // After the note, so the row this broadcast carries already holds the
        // last_message_at the note just bumped — the inbox lands on its final
        // state in one step instead of flickering through the old preview.
        broadcast(new ConversationUpdated($conversation));
        broadcast(new ConversationTransferred($conversation, $actor, $target));

        return response()->json([
            'message' => 'Conversation transferred',
            'data' => new ConversationResource($conversation),
        ]);
    }

    /**
     * Take an active conversation over from whoever is holding it ("assumir").
     *
     * The same assignment transfer performs, with the trust running the other
     * way: transfer is done BY the assignee and therefore asks isAccessibleBy(),
     * while a take-over is by definition performed by someone who is *not* the
     * assignee — asking the same question would refuse every legitimate call.
     * What remains is the boundary that actually matters, connection access,
     * which is exactly the gate accept() uses to let any agent pull a thread out
     * of the queue: whoever can already read the thread may claim it.
     *
     * The customer is told nothing. They are mid-conversation, and the
     * connection's accept greeting would land as a second hello — the handover
     * is an internal fact, so it stays internal.
     */
    public function takeOver(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->with(['connection', 'agent'])->findOrFail($id);

        // E-mail is a shared inbox: every member already replies without the
        // thread being assigned, so there is nothing to take over.
        if ($conversation->connection?->channel === Channel::Email) {
            return response()->json([
                'message' => 'E-mail conversations are a shared inbox and have no assignee',
            ], 400);
        }

        // Pending and AI-handled threads belong to nobody — accept() is the
        // door for those, and it also stops the flow that is still running.
        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        if ((int) $conversation->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => 'Conversation is already assigned to you',
            ], 400);
        }

        // Taking over is the one move that would hand an exclusive thread's
        // history to someone its handler did not choose. A transfer still
        // works: that is the handler (or an owner) choosing.
        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        $actor = Auth::user();
        $previousAgent = $conversation->agent;

        $conversation->user_id = $actor->id;
        $conversation->needs_human = false;
        $conversation->save();

        $conversation->load('agent');

        // Written into the thread rather than only into the log: the agent who
        // comes back to a conversation that is no longer theirs deserves to
        // find out where it went from the conversation itself.
        if ($previousAgent) {
            SystemMessage::info(
                $conversation,
                "{$actor->name} took over this conversation from {$previousAgent->name}.",
                self::INFO_TAKEN_OVER,
                ['from' => $previousAgent->name, 'to' => $actor->name],
            );
        } else {
            SystemMessage::info(
                $conversation,
                "{$actor->name} took this conversation.",
                self::INFO_ASSIGNED,
                ['to' => $actor->name],
            );
        }

        $this->logAssignmentChange('taken over', $conversation, $previousAgent?->id, $actor->id);

        broadcast(new ConversationUpdated($conversation));

        // Only worth an event when somebody actually lost the thread: an active
        // conversation with no assignee has no one to notify.
        if ($previousAgent) {
            broadcast(new ConversationTakenOver($conversation, $previousAgent, $actor));
        }

        return response()->json([
            'message' => 'Conversation taken over',
            'data' => new ConversationResource($conversation),
        ]);
    }

    /**
     * Open a closed conversation again and hand it to whoever asked.
     *
     * The counterpart of the automatic routing a returning customer gets
     * (LastAgentRouter), with rules of its own — see ConversationReopen: the
     * `conversations.reopen` permission (on the route), the contact's latest
     * conversation only, and the channel's reply window where there is one.
     *
     * Beyond the permission, gated on connection access only, like take-over: the agent doing
     * this is very often *not* the one who closed the thread, which is the
     * whole point of the action. When the thread was somebody else's it also
     * changes hands, and the thread carries a note for each half of that.
     */
    public function reopen(int $id)
    {
        $conversation = Conversation::visibleTo(Auth::user())
            ->with(['connection', 'contact', 'agent'])
            ->findOrFail($id);

        // Reopening makes the clicker the handler, so it is a take-over of a
        // closed exclusive thread — same rule.
        if ($refusal = $this->refuseIfExclusive($conversation)) {
            return $refusal;
        }

        $check = ConversationReopen::reopen($conversation, Auth::user());

        if (! $check->allowed) {
            // Stable `code`, worded by the SPA; the English below is for API
            // callers. `conversation_id` points at the thread the agent should
            // look at instead — the one already live with this contact, or the
            // newer one — rather than leave them guessing where it went.
            return response()->json(array_filter([
                'message' => self::REOPEN_REFUSALS[$check->reason] ?? 'This conversation cannot be reopened.',
                'code' => $check->reason,
                'conversation_id' => $check->otherThread?->id,
            ], fn ($value) => $value !== null), self::reopenRefusalStatus($check->reason));
        }

        return response()->json([
            'message' => 'Conversation reopened',
            'data' => new ConversationResource($conversation),
        ]);
    }

    /**
     * 409 for the refusals that mean "the world moved while you were looking
     * at it" — somebody opened a thread with this contact, a newer one exists,
     * or this one is not closed any more — and 422 for the ones that are a
     * property of the channel and read the same however often it is retried.
     */
    private static function reopenRefusalStatus(?string $reason): int
    {
        return in_array($reason, [
            ConversationReopen::BLOCKED_ALREADY_OPEN,
            ConversationReopen::BLOCKED_NOT_LATEST,
            ConversationReopen::BLOCKED_NOT_RESOLVED,
        ], true) ? 409 : 422;
    }

    /**
     * One line per assignment change, in the application log.
     *
     * The note in the thread answers "who has this?" while somebody is reading
     * the conversation; this answers it afterwards. Threads scroll, and "who
     * moved this, when, and who was holding it before" is exactly the question
     * that gets asked days later — by which point the note is thousands of
     * messages up, and ids (not names, which change) are what can be joined
     * back to the rest of the system.
     */
    protected function logAssignmentChange(string $action, Conversation $conversation, ?int $fromUserId, int $toUserId): void
    {
        Log::info("Conversation {$action}", [
            'conversation_id' => $conversation->id,
            'connection_id' => $conversation->connection_id,
            'tenant_id' => $conversation->connection?->tenant_id,
            'actor_id' => Auth::id(),
            'from_user_id' => $fromUserId,
            'to_user_id' => $toUserId,
        ]);
    }

    /**
     * Accept semantics: assign to the current agent, mark Active, clear the
     * human flag, stop any running flow when taking over from the AI, then
     * broadcast + send the connection's accept message. Shared by accept() and
     * bulkUpdateStatus(). Returns false, having changed nothing, when the
     * conversation is no longer Pending/AiHandling once its row is locked.
     */
    protected function applyAccept(Conversation $conversation): bool
    {
        // Claimed under a row lock. Two agents clicking Accept in the same
        // instant both read "Pending" before either wrote, so both won: the
        // customer got two accept messages, the thread two notes, and it
        // silently belonged to whoever saved last. Under the lock the later
        // request re-reads the earlier one's write and backs off.
        $wasAiHandling = DB::transaction(function () use ($conversation) {
            $locked = Conversation::query()->lockForUpdate()->find($conversation->id);

            if (! $locked || ! in_array($locked->status, [Status::Pending, Status::AiHandling], true)) {
                return null;
            }

            $wasAiHandling = $locked->status === Status::AiHandling;

            $locked->user_id = Auth::id();
            $locked->status = Status::Active;
            $locked->needs_human = false;

            // The automatic status note is suppressed here because the note written
            // a few lines below says more: it names who picked the thread up, which
            // "pending → active" only implies. Two notes for one click is noise.
            ConversationObserver::withoutStatusNote(fn () => $locked->save());

            return $wasAiHandling;
        });

        if ($wasAiHandling === null) {
            return false;
        }

        // The rest of this method (and the bulk loop) works with the caller's
        // instance; bring it up to the row just written.
        $conversation->refresh();

        // Taking over from the AI: stop the running flow so it no longer auto-replies.
        if ($wasAiHandling) {
            (new \App\Services\Flow\FlowExecutor)->stopFlow($conversation);
        }

        // Picking a thread out of the queue was the one assignment that left no
        // trace anywhere: transfers and take-overs have written a note into the
        // thread for a while, but the most common of the three recorded only a
        // changed `user_id`, so neither the conversation nor the live board
        // could say who picked it up or when. Same code and same copy as a
        // take-over with nobody to take it from, because that is the same event.
        //
        // Before the broadcast, so the inbox row lands on its final preview in
        // one step instead of flickering through the old one.
        SystemMessage::info(
            $conversation,
            Auth::user()->name.' took this conversation.',
            self::INFO_ASSIGNED,
            ['to' => Auth::user()->name],
        );

        broadcast(new ConversationUpdated($conversation));

        // Send accept message AFTER broadcasting conversation update
        $automatedMessageService = new AutomatedMessageService;
        $acceptMessage = $automatedMessageService->getAcceptMessage($conversation->connection, Auth::user());

        if ($acceptMessage) {
            try {
                $messageService = new MessageService;
                $acceptMsg = $messageService->sendMessage($conversation, ['message' => $acceptMessage]);

                $acceptMsg?->update(['sent_by_user_id' => Auth::id()]);

                if ($acceptMsg) {
                    broadcast(new MessageReceived($acceptMsg));
                    broadcast(new ConversationUpdated($acceptMsg->conversation));
                }
            } catch (\Throwable $th) {
                Log::error('ConversationController: Failed to send accept message', [
                    'conversation_id' => $conversation->id,
                    'error' => $th->getMessage(),
                ]);
            }
        }

        return true;
    }

    /**
     * Resolve semantics (assumes the conversation is Active and the caller is
     * authorised): send the connection's closing message, mark Resolved, then
     * broadcast. Shared by resolve() and bulkUpdateStatus(); the queued inbox
     * send resolves through the same service.
     */
    protected function applyResolve(Conversation $conversation): void
    {
        app(ConversationResolver::class)->resolve($conversation, Auth::user());
    }

    /**
     * Bulk status update: apply accept semantics (→ Active) or resolve semantics
     * (→ Resolved) to many conversations at once, scoped to the tenant. Each
     * conversation is skipped (not failed) when it isn't eligible for the
     * requested transition, so a mixed selection updates only what it can.
     */
    public function bulkUpdateStatus(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'status' => ['required', 'string', Rule::in([Status::Active->value, Status::Resolved->value])],
        ]);

        $target = Status::from($validated['status']);

        $conversations = Conversation::with('connection')
            ->visibleTo(Auth::user())
            ->whereIn('id', $validated['ids'])
            ->get();

        $updated = 0;
        $skipped = 0;

        foreach ($conversations as $conversation) {
            try {
                if ($target === Status::Active) {
                    // Accept: only from the Pending queue or from the AI.
                    if (! in_array($conversation->status, [Status::Pending, Status::AiHandling], true)) {
                        $skipped++;

                        continue;
                    }

                    if (! $conversation->isReadableBy(Auth::user())) {
                        $skipped++;

                        continue;
                    }

                    // False when a colleague claimed it between the read above
                    // and the lock: skipped, like any other ineligible row.
                    if ($this->applyAccept($conversation)) {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } else { // Status::Resolved
                    // Resolve: only Active, and only accessible conversations
                    // (own, or any e-mail shared-inbox conversation) unless owner.
                    if ($conversation->status !== Status::Active
                        || ! $conversation->isAccessibleBy(Auth::user())) {
                        $skipped++;

                        continue;
                    }

                    $this->applyResolve($conversation);
                    $updated++;
                }
            } catch (\Throwable $th) {
                $skipped++;
                Log::error('ConversationController: Bulk status update failed for conversation', [
                    'conversation_id' => $conversation->id,
                    'error' => $th->getMessage(),
                ]);
            }
        }

        // Ids that were not found or belong to another tenant are also skipped.
        $skipped += count($validated['ids']) - $conversations->count();

        return response()->json([
            'message' => 'Conversations updated',
            'updated' => $updated,
            'skipped' => $skipped,
            'status' => $target->value,
        ]);
    }

    public function syncTags(int $id, Request $request)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $tags = $request->input('tags', []);

        $validTagIds = Tag::where('tenant_id', Auth::user()->tenant_id)
            ->whereIn('id', $tags)
            ->pluck('id')
            ->toArray();

        $conversation->tags()->sync($validTagIds);

        broadcast(new ConversationUpdated($conversation));

        return response()->json([
            'message' => 'Conversation tags updated',
        ]);
    }

    public function editMessage(int $id, int $message_id, Request $request)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $message = $conversation->messages()->where('id', $message_id)->firstOrFail();

        if ($message->sender_type !== SenderType::Outgoing) {
            return response()->json([
                'message' => 'Only outgoing messages can be edited',
            ], 400);
        }

        try {
            $messageService = new MessageService;
            $editedMessage = $messageService->editMessage($message, $request->all());

            broadcast(new ConversationUpdated($conversation));
            broadcast(new MessageReceived($editedMessage));

            return response()->json([
                'data' => new MessageResource($editedMessage),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (UpstreamServiceException $th) {
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            // "O Instagram não permite editar mensagens já enviadas." — final,
            // so the composer should stop offering the button, not retry.
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to edit message', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível editar a mensagem. Tente novamente em instantes.',
            ], 500);
        }
    }

    public function deleteMessage(int $id, int $message_id)
    {
        $conversation = Conversation::visibleTo(Auth::user())->findOrFail($id);

        if (! $conversation->isAccessibleBy(Auth::user())) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($conversation->status !== Status::Active) {
            return response()->json([
                'message' => 'Conversation is not active',
            ], 400);
        }

        $message = $conversation->messages()->where('id', $message_id)->firstOrFail();

        if ($message->sender_type !== SenderType::Outgoing) {
            return response()->json([
                'message' => 'Only outgoing messages can be deleted',
            ], 400);
        }

        try {
            $messageService = new MessageService;
            $messageService->deleteMessage($message);

            broadcast(new ConversationUpdated($conversation));

            return response()->json([
                'data' => new MessageResource($message),
            ]);
        } catch (UpstreamServiceException $th) {
            return $th->toResponse();
        } catch (ChannelCapabilityException $th) {
            return response()->json(['message' => $th->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('ConversationController: failed to delete message', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível apagar a mensagem. Tente novamente em instantes.',
            ], 500);
        }
    }
}
