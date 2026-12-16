<?php

namespace App\Services\Webhook\Handlers\Chat;

use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Events\MessageUpdated;
use App\Jobs\DownloadInboundMedia;
use App\Jobs\SyncContactPhoto;
use App\Jobs\SyncApiwayConnectionStatus;
use App\Jobs\SyncGroupMetadata;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\ParkedInboundMessage;
use App\Services\Message\Apiway\ButtonReply;
use App\Services\Contact\ContactConnections;
use App\Services\Contact\PhoneBookContacts;
use App\Services\Contact\Photo\ContactPhotoSyncer;
use App\Services\Conversation\CallLog;
use App\Services\Conversation\GroupConversationService;
use App\Services\Conversation\LastAgentRouter;
use App\Services\Flow\CallNodes;
use App\Services\Flow\FlowExecutor;
use App\Services\Flow\FlowRunner;
use App\Services\Media\MediaFilename;
use App\Services\Media\MediaStorage;
use App\Services\Message\VCard;
use App\Services\Message\ViewOnce;
use App\Services\Webhook\Contracts\ChatHandlerInterface;
use App\Services\Webhook\Contracts\DownloadsInboundMedia;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Services\Incident\IncidentResponder;

/**
 * Inbound webhook handler for the WhatsApp API Way channel.
 *
 * Unlike W-API (which sends a flat `{ event: "webhookReceived", msgContent, sender, chat }`
 * payload), API Way forwards the **native whatsmeow event** wrapped as `{ "event": {...} }`:
 *   - Message event:  event.Info { ID, Chat, Sender, SenderAlt, PushName, IsFromMe,
 *                     IsGroup, Timestamp, Type } + event.Message { conversation | imageMessage | ... }
 *   - Receipt event:  event.MessageIDs[], event.Type (delivered/read/played), event.MessageSource
 *
 * Identities use LID addressing; the real phone number is in `SenderAlt`
 * (e.g. `6282122787699:73@s.whatsapp.net`).
 */
class WhatsappApiwayHandler implements ChatHandlerInterface, DownloadsInboundMedia
{
    /** Message types whose bytes are fetched after the message is broadcast. */
    private const MEDIA_TYPES = [
        MessageType::Image,
        MessageType::Video,
        MessageType::Audio,
        MessageType::Document,
        MessageType::Sticker,
    ];

    /**
     * The Message fields that are encryption/session plumbing rather than
     * content: the group sender-key hand-out, and the context envelope holding
     * the device list and message secret. A node made up of nothing but these
     * has no body to render.
     */
    private const ENVELOPE_KEYS = [
        'messageContextInfo',
        'senderKeyDistributionMessage',
    ];

    /** waE2E.ProtocolMessage_REVOKE — "delete for everyone". */
    private const PROTOCOL_TYPE_REVOKE = 0;

    /**
     * Marks, in `meta`, a message stored from an UndecryptableMessage event: a
     * placeholder with no content yet, filled in when the readable copy (same
     * ID) arrives. See handle() and fillPlaceholder().
     */
    private const UNDECRYPTABLE_FLAG = 'Undecryptable';

    public function handle(Connection $connection, array $payload)
    {
        // API Way wraps each whatsmeow event as:
        //   { event: {...}, instanceName, type: "Message"|"Receipt"|"Presence"|..., userID }
        // The top-level `type` is the authoritative discriminator.
        $type = $payload['type'] ?? null;
        $event = $payload['event'] ?? $payload['data'] ?? $payload;

        // The core's connect/disconnect slots may name the event in `event`
        // itself ("logged_out") rather than wrapping a whatsmeow object.
        if ($type === null && is_string($event)) {
            $type = $event;
            $event = $payload;
        }

        if (is_string($type) && ($delay = self::connectionEventDelay($type)) !== null) {
            SyncApiwayConnectionStatus::dispatchFor($connection, $delay);

            return;
        }

        if (! is_array($event)) {
            Log::warning('WhatsappApiwayHandler: event is not an object', ['value_type' => gettype($event)]);

            return;
        }

        // A view-once picture WhatsApp did not hand to this linked device —
        // the phone has it, we are only told it exists. Kept as a message with
        // nothing in it, so the thread shows that the customer sent something
        // (and the flow hears it) instead of looking silent.
        if ($type === 'UndecryptableMessage' && ($event['UnavailableType'] ?? null) === 'view_once' && isset($event['Info'])) {
            $type = 'Message';
            $event['Message'] = [];
            $event['IsViewOnce'] = true;
        } elseif ($type === 'UndecryptableMessage' && isset($event['Info']) && ! ($event['Info']['IsGroup'] ?? false) && ! ($event['Info']['IsFromMe'] ?? false)) {
            // Any other private message WhatsApp did not let this device read.
            // whatsmeow asks the sender's phone for it again, and the readable
            // copy (same ID) usually follows — sometimes hours later, sometimes
            // never. For an ads lead this event is often the first, and the only
            // one that names the sender's number, so dropping it ("unhandled
            // event") left the lead with no thread and no flow. It is kept as an
            // empty placeholder: the thread opens and the flow greets now, and
            // the readable copy fills the same message in (fillPlaceholder).
            $type = 'Message';
            $event['Message'] = [];
            $event[self::UNDECRYPTABLE_FLAG] = true;
        }

        $event = ViewOnce::unwrap($event);

        $isMessage = $type === 'Message' || (isset($event['Info']) && array_key_exists('Message', $event));
        $isReceipt = $type === 'Receipt' || isset($event['MessageIDs']);

        if ($isMessage) {
            $info = $event['Info'] ?? [];

            // WhatsApp device-level control traffic (disappearing-message sync,
            // app-state/history sync, key exchange). It carries no body, so
            // persisting it would only add blank "unsupported" rows — every
            // type but REVOKE is dropped.
            if (isset($event['Message']['protocolMessage'])) {
                $protocol = $event['Message']['protocolMessage'];

                // "Delete for everyone" is not an event of its own: it arrives
                // as a plain message whose only payload is a REVOKE protocol
                // node naming the victim in key.ID.
                if ($this->isRevoke($protocol)) {
                    $this->handleRevoke($connection, $event, $protocol);

                    return;
                }

                Log::info('WhatsappApiwayHandler: skipping protocol message', [
                    'connection_id' => $connection->id,
                    'protocol_type' => $protocol['type'] ?? null,
                    'message_id' => $info['ID'] ?? null,
                ]);

                return;
            }

            // In a group whatsmeow delivers each message TWICE, under the same
            // ID: first the sender-key distribution (encryption plumbing, no
            // body), then the real content. Storing the first one produced a
            // blank "unsupported" bubble, and — racing the second — a duplicate
            // conversation, because both events missed the same find-or-create
            // SELECT. Envelope-only events carry nothing, so they are dropped.
            if (! ViewOnce::is($event) && ! $this->isUndecryptable($event) && $this->isEnvelopeOnly($event['Message'] ?? [])) {
                Log::info('WhatsappApiwayHandler: skipping envelope-only message', [
                    'connection_id' => $connection->id,
                    'message_id' => $info['ID'] ?? null,
                    'keys' => array_keys($event['Message'] ?? []),
                ]);

                return;
            }

            // `status@broadcast` (other people's Stories) and broadcast-list
            // JIDs are one-to-many pseudo-chats, not conversations — whatsmeow
            // flags them IsGroup, so without this they were landing in the
            // inbox as group threads. Recipients of a broadcast list still get
            // the message as a normal 1:1 chat, so nothing is lost by dropping
            // the sender-side echo.
            if ($this->isBroadcastChat($info['Chat'] ?? null)) {
                Log::info('WhatsappApiwayHandler: skipping broadcast chat', [
                    'connection_id' => $connection->id,
                    'chat' => $info['Chat'] ?? null,
                    'message_id' => $info['ID'] ?? null,
                ]);

                return;
            }

            // A reaction is not a message of its own — it decorates one that
            // already exists, in a private chat or a group alike.
            if (isset($event['Message']['reactionMessage'])) {
                $this->handleReaction($connection, $event);

                return;
            }

            if ($info['IsGroup'] ?? false) {
                $this->handleGroupMessage($connection, $event);

                return;
            }

            if ($info['IsFromMe'] ?? false) {
                $this->handleOwnMessage($connection, $event);

                return;
            }

            $this->handleReceived($connection, $event);

            return;
        }

        if ($isReceipt) {
            $this->handleReceipt($connection, $event);

            return;
        }

        // Group metadata events: GroupInfo (subject changed) and JoinedGroup
        // (this phone entered a group, carries the current subject).
        if (in_array($type, ['GroupInfo', 'JoinedGroup'], true)) {
            $this->handleGroupMetadata($connection, $event);

            return;
        }

        // whatsmeow's Picture event covers a person's avatar and a group's
        // photo alike; Remove distinguishes a change from a deletion.
        if ($type === 'Picture') {
            $this->handlePictureChange($connection, $event);

            return;
        }

        // A contact saved or edited in the address book of the phone this
        // connection runs on. The core forwards only live changes (its full
        // sync is off), so a reconnect does not replay the whole book.
        if ($type === 'Contact') {
            $this->handleAddressBookContact($connection, $event);

            return;
        }

        // Voice/video calls. whatsmeow emits the full signalling but implements
        // no call media at all, so a call can only ever be watched here (and,
        // one day, rejected) — never answered. Recorded as a note in the thread
        // so the customer who rang is not simply missing from it.
        if (str_starts_with((string) $type, 'Call') || $type === 'UnknownCallEvent') {
            $this->handleCallEvent($connection, (string) $type, $event);

            return;
        }

        // Presence / unknown events — just logged, to capture new event types.
        // Connection events never reach here: they are routed to a status
        // check at the top of handle().
        Log::info('WhatsappApiwayHandler: unhandled event', [
            'connection_id' => $connection->id,
            'type' => $type,
            'keys' => array_keys($event),
        ]);
    }

    private function handleReceived(Connection $connection, array $event, bool $replayed = false)
    {
        $info = $event['Info'] ?? [];
        $messageId = $info['ID'] ?? null;
        $lid = $this->getContactLid($event);
        $phone = $this->resolvePhoneFromJids($connection, $this->partnerJids($event));
        $isPlaceholder = $this->isUndecryptable($event);

        // A lead first seen only by @lid is now named by number: the thread
        // and the contact move to the number before anything looks them up.
        if ($phone !== null) {
            $this->adoptLidThread($connection, $phone, $lid);
        }

        // The number when there is one; a lead nobody has seen with a number
        // yet gets a thread keyed by the @lid (lidThreadKey).
        $chatKey = $phone ?? $this->lidThreadKey($lid);
        $contactName = $this->getContactName($event) ?: $chatKey;
        $messageType = $this->getMessageType($event);

        // Checked before a thread is chosen: a stripped re-delivery of a stored
        // message must never open a second thread under the @lid.
        if ($messageId && $this->alreadyStored($connection, $messageId)) {
            // Unless what is stored is a placeholder: the readable copy fills it in.
            if (! $isPlaceholder && $this->fillPlaceholder($connection, $messageId, $event)) {
                return;
            }

            Log::info('WhatsappApiwayHandler: message already stored on this connection', [
                'message_id' => $messageId,
                'unavailable_request_id' => $event['UnavailableRequestID'] ?? null,
            ]);

            return;
        }

        if (! $messageId || ! $chatKey) {
            // With @lid threads switched off, an unresolvable @lid waits until a
            // later event says whose @lid that is (replayParked).
            $parked = $messageId && $lid && $this->park($connection, $lid, $messageId, $event);

            Log::warning('WhatsappApiwayHandler: missing required fields', [
                'message_id' => $messageId,
                'phone' => $phone,
                'lid' => $lid,
                'unavailable_request_id' => $event['UnavailableRequestID'] ?? null,
                'parked' => $parked,
            ]);

            return;
        }

        $isNewConversation = false;
        $conversationForWelcome = null;

        $message = DB::transaction(function () use ($connection, $event, $messageId, $phone, $chatKey, $lid, $contactName, $messageType, &$isNewConversation, &$conversationForWelcome) {
            $contact = Contact::createFromExternalData($connection, $chatKey, $contactName, $phone);
            $this->rememberLid($contact, $lid);
            if ($phone !== null) {
                SyncContactPhoto::dispatchIfStale($contact, $connection);
            }

            $conversation = Conversation::where('external_id', $chatKey)
                ->where('contact_id', $contact->id)
                ->where('connection_id', $connection->id)
                ->whereIn('status', [ConversationStatus::Active, ConversationStatus::Pending, ConversationStatus::AiHandling])
                ->first();

            // A contact back within the connection's tolerance, while the agent who
            // served them is online, continues that thread instead of a new one.
            $conversation ??= LastAgentRouter::reopenPrevious($connection, $contact, (string) $chatKey, (string) $messageId);

            if (! $conversation) {
                $conversation = Conversation::create([
                    'contact_id' => $contact->id,
                    'connection_id' => $connection->id,
                    'external_id' => $chatKey,
                    'status' => ConversationStatus::Pending,
                ]);
                $isNewConversation = true;
                $conversationForWelcome = $conversation;
            }

            if ($conversation->messages()->where('external_id', $messageId)->lockForUpdate()->exists()) {
                Log::info('WhatsappApiwayHandler: duplicate message ignored', ['message_id' => $messageId]);

                return null;
            }

            return $conversation->messages()->create([
                'external_id' => $messageId,
                'sender_type' => SenderType::Incoming,
                'message_type' => $messageType,
                'body' => $this->getMessageBody($event),
                'replied_message_id' => $this->repliedMessageId($conversation, $event),
                'sent_at' => $this->getMessageSentAt($event),
                'delivery_at' => $this->getMessageSentAt($event),
                'meta' => $event,
            ]);
        });

        if (! $message) {
            return;
        }

        if (in_array($messageType, self::MEDIA_TYPES, true)) {
            DownloadInboundMedia::dispatchFor($message);
        }

        broadcast(new MessageReceived($message));
        broadcast(new ConversationUpdated($message->conversation->load('contact')));

        // Anything this person sent earlier that had to wait for their number
        // goes in ahead of the flow, so the flow starts once, on the thread as
        // it really happened.
        if (! $replayed) {
            $this->replayParked($connection, $lid);
        }

        if ($replayed && ! $isNewConversation) {
            // A message from the past is never an answer to whatever the flow
            // is asking now. The one thing it can still be is the opening
            // message nobody greeted.
            try {
                FlowRunner::openIfFirst($message->conversation);
            } catch (\Throwable $th) {
                Log::error('WhatsappApiwayHandler: failed to start flow', ['error' => $th->getMessage()]);
            }

            return;
        }

        // A placeholder in a thread already under way answers nothing yet: the
        // flow hears the readable copy (fillPlaceholder). In a new thread it is
        // the opening message, and the flow greets below as for any other.
        if ($isPlaceholder && ! $isNewConversation) {
            return;
        }

        // An incident is on and its notice answered this message: the flow
        // does not answer it again (IncidentResponder).
        if (! $replayed && ! $isPlaceholder && IncidentResponder::intercept($message)) {
            return;
        }

        if ($isNewConversation && $conversationForWelcome) {
            // A contact who came straight back reaches the agent who was
            // already helping them; the bot is for strangers.
            $returnedToAgent = LastAgentRouter::route($conversationForWelcome);

            if (! $returnedToAgent && $connection->flow_id) {
                try {
                    FlowRunner::start($conversationForWelcome);
                } catch (\Throwable $th) {
                    Log::error('WhatsappApiwayHandler: failed to start flow', ['error' => $th->getMessage()]);
                }
            }
        } else {
            try {
                FlowRunner::resume($message->conversation, $this->getMessageBody($event) ?? '');
            } catch (\Throwable $th) {
                Log::error('WhatsappApiwayHandler: failed to resume flow', ['error' => $th->getMessage()]);
            }
        }
    }

    /**
     * Echo of a message sent from the connected phone itself (IsFromMe). For
     * messages we sent through the API the row already exists (matched by
     * external_id); otherwise we record the outgoing message.
     */
    private function handleOwnMessage(Connection $connection, array $event)
    {
        $info = $event['Info'] ?? [];
        $messageId = $info['ID'] ?? null;
        $lid = $this->getContactLid($event);
        $phone = $this->resolvePhoneFromJids($connection, $this->partnerJids($event));

        if ($phone !== null) {
            $this->adoptLidThread($connection, $phone, $lid);
        }

        $chatKey = $phone ?? $this->lidThreadKey($lid);

        if (! $messageId || ! $chatKey) {
            return;
        }

        if ($this->alreadyStored($connection, $messageId)) {
            return; // already recorded (e.g. sent via our API, or re-delivered)
        }

        $message = DB::transaction(function () use ($connection, $event, $messageId, $phone, $chatKey, $lid) {
            $conversation = Conversation::where('connection_id', $connection->id)
                ->where('external_id', $chatKey)
                ->whereIn('status', [ConversationStatus::Active, ConversationStatus::Pending, ConversationStatus::AiHandling])
                ->first();

            if (! $conversation) {
                $contact = Contact::createFromExternalData($connection, $chatKey, $chatKey, $phone);
                $this->rememberLid($contact, $lid);
                $conversation = Conversation::create([
                    'contact_id' => $contact->id,
                    'connection_id' => $connection->id,
                    'external_id' => $chatKey,
                    'status' => ConversationStatus::Pending,
                ]);
            }

            // An echo can land on a row we already hold; a missing quote in it
            // must not unlink one we stored.
            return $conversation->messages()->updateOrCreate(
                ['external_id' => $messageId],
                array_filter([
                    'sender_type' => SenderType::Outgoing,
                    'message_type' => $this->getMessageType($event),
                    'body' => $this->getMessageBody($event),
                    'replied_message_id' => $this->repliedMessageId($conversation, $event),
                    'sent_at' => $this->getMessageSentAt($event),
                    'meta' => $event,
                ], fn ($value, $key) => $key !== 'replied_message_id' || $value !== null, ARRAY_FILTER_USE_BOTH),
            );
        });

        if ($message) {
            if (in_array($message->message_type, self::MEDIA_TYPES, true)) {
                DownloadInboundMedia::dispatchFor($message);
            }
            broadcast(new MessageReceived($message));
            broadcast(new ConversationUpdated($message->conversation));
        }

        // An echo from the phone names both identities of the person it was
        // sent to, which may be the first time their @lid is tied to a number.
        $this->replayParked($connection, $lid);
    }

    /**
     * Message posted in a WhatsApp group. Follows the channel-agnostic model in
     * GroupConversationService: conversation keyed by the full group JID
     * (…@g.us), the group itself is an is_group contact, and each incoming
     * message records its real sender (phone from SenderAlt — identities use
     * LID addressing) plus a conversation_participants row. Flows never run.
     *
     * whatsmeow Message events carry no group subject, so a new group is created
     * with the JID local part as a placeholder and SyncGroupMetadata reads the
     * real subject from the core straight after (GroupInfo/JoinedGroup webhooks
     * only ever fire on a rename or a join, never for groups that predate the
     * connection). A manual rename (name_locked) still wins over both.
     */
    private function handleGroupMessage(Connection $connection, array $event): void
    {
        $info = $event['Info'] ?? [];
        $groupJid = $info['Chat'] ?? null;
        $messageId = $info['ID'] ?? null;
        $messageType = $this->getMessageType($event);
        $isFromMe = $info['IsFromMe'] ?? false;

        if (! $messageId || ! $groupJid) {
            Log::warning('WhatsappApiwayHandler: missing required group fields', [
                'message_id' => $messageId,
                'group_jid' => $groupJid,
            ]);

            return;
        }

        $senderPhone = null;
        $senderName = null;
        $senderLid = null;

        if (! $isFromMe) {
            // Sender JIDs only — Chat is the group here, never the member.
            $senderJids = [$info['SenderAlt'] ?? null, $info['Sender'] ?? null];
            $senderLid = $this->lidFromJids($senderJids);
            $senderPhone = $this->resolvePhoneFromJids($connection, $senderJids);

            if (! $senderPhone) {
                Log::warning('WhatsappApiwayHandler: group message without an identifiable sender', [
                    'message_id' => $messageId,
                    'lid' => $senderLid,
                ]);

                return;
            }

            $senderName = ($info['PushName'] ?? null) ?: $senderPhone;
        }

        if ($this->alreadyStored($connection, $messageId)) {
            Log::info('WhatsappApiwayHandler: group message already stored on this connection', [
                'message_id' => $messageId,
            ]);

            return;
        }

        // The group's own contact is resolved (and refreshed) before anything
        // else, because a removed group must keep its identity: whatsmeow never
        // carries the group's picture on a message event, and the subject comes
        // from /v1/group/group-metadata — both keep running while the messages
        // are dropped.
        $groupContact = GroupConversationService::resolveGroupContact(
            $connection,
            $groupJid,
            $this->groupFallbackTitle($groupJid),
            renameIfChanged: false,
        );

        SyncContactPhoto::dispatchIfStale($groupContact, $connection);
        SyncGroupMetadata::dispatchIfStale($groupContact, $connection);

        // The workspace's own notice group is usually taken off the inbox, yet its
        // back office still has to read who answered a notice there
        // (SupportDeskReader::groupMessages): stored, and kept off every panel.
        $storedQuietly = $groupContact->isRemovedGroup() && ! $isFromMe && $this->isSupportDeskGroup($connection, $groupJid);

        if ($groupContact->isRemovedGroup() && ! $storedQuietly) {
            Log::info('WhatsappApiwayHandler: dropping message from a removed group', [
                'connection_id' => $connection->id,
                'group_jid' => $groupJid,
                'message_id' => $messageId,
            ]);

            return;
        }

        // Locked around the transaction, not inside it: concurrent webhooks for
        // this group must not each create their own conversation row.
        $message = GroupConversationService::lockChat($connection, $groupJid, fn () => DB::transaction(function () use ($connection, $event, $groupJid, $messageId, $messageType, $isFromMe, $senderPhone, $senderName, $senderLid) {
            $conversation = GroupConversationService::resolveConversation(
                $connection,
                $groupJid,
                $this->groupFallbackTitle($groupJid),
                renameIfChanged: false,
            );

            if ($conversation->messages()->where('external_id', $messageId)->lockForUpdate()->exists()) {
                Log::info('WhatsappApiwayHandler: duplicate group message ignored', ['message_id' => $messageId]);

                return null;
            }

            if ($isFromMe) {
                // Echo of a message sent from the phone (or already saved via
                // our API — caught by the duplicate check above).
                return $conversation->messages()->create([
                    'external_id' => $messageId,
                    'sender_type' => SenderType::Outgoing,
                    'message_type' => $messageType,
                    'body' => $this->getMessageBody($event),
                    'replied_message_id' => $this->repliedMessageId($conversation, $event),
                    'sent_at' => $this->getMessageSentAt($event),
                    'meta' => $event,
                ]);
            }

            $sender = Contact::createFromExternalData($connection, $senderPhone, $senderName, $senderPhone);
            $this->rememberLid($sender, $senderLid);
            SyncContactPhoto::dispatchIfStale($sender, $connection);
            GroupConversationService::addParticipant($conversation, $sender);

            return $conversation->messages()->create([
                'external_id' => $messageId,
                'contact_id' => $sender->id,
                'sender_type' => SenderType::Incoming,
                'message_type' => $messageType,
                'body' => $this->getMessageBody($event),
                'replied_message_id' => $this->repliedMessageId($conversation, $event),
                'sent_at' => $this->getMessageSentAt($event),
                'delivery_at' => $this->getMessageSentAt($event),
                'meta' => $event,
            ]);
        }));

        if (! $message || $storedQuietly) {
            return;
        }

        if (in_array($messageType, self::MEDIA_TYPES, true)) {
            DownloadInboundMedia::dispatchFor($message);
        }

        broadcast(new MessageReceived($message));
        broadcast(new ConversationUpdated($message->conversation->load('contact')));

        // No flow automation in groups (also guarded in FlowExecutor).
    }

    /** A group the workspace's own back office reads through the public API. */
    private function isSupportDeskGroup(Connection $connection, string $groupJid): bool
    {
        return in_array($groupJid, (array) config('services.support_desk.groups'), true)
            && in_array((int) $connection->tenant_id, (array) config('services.support_desk.tenants'), true);
    }

    /**
     * REVOKE — "delete for everyone", from the customer or from the connected
     * phone alike. Nothing is removed on our side: the row is stamped
     * `unsend_at`, which is what every other channel does and what the panel
     * renders as "this message was deleted".
     *
     * The event is keyed on the *victim's* id (`key.ID`), not on `Info.ID` —
     * the revoke carries an id of its own that we never store.
     */
    private function handleRevoke(Connection $connection, array $event, array $protocol): void
    {
        $info = $event['Info'] ?? [];
        $targetExternalId = $this->messageKeyId($protocol['key'] ?? []);

        if (! $targetExternalId) {
            Log::warning('WhatsappApiwayHandler: revoke without a target', [
                'connection_id' => $connection->id,
                'message_id' => $info['ID'] ?? null,
            ]);

            return;
        }

        $message = Message::whereHas('conversation', fn ($q) => $q->where('connection_id', $connection->id))
            ->where('external_id', $targetExternalId)
            ->first();

        if (! $message) {
            // Deleting a message older than this connection's history, or one
            // that was dropped on the way in (broadcast chat, removed group).
            Log::info('WhatsappApiwayHandler: revoke target not found', [
                'connection_id' => $connection->id,
                'target_external_id' => $targetExternalId,
            ]);

            return;
        }

        // A re-delivered revoke must not push the deletion time forward, but it
        // still gets re-broadcast: the first one may have raced a panel that
        // was offline.
        if ($message->unsend_at === null) {
            $message->update([
                'unsend_at' => $this->parseTimestamp($info['Timestamp'] ?? null),
                'meta' => array_merge($message->meta ?? [], ['delete_payload' => $event]),
            ]);
        }

        broadcast(new MessageUpdated($message));

        // The list preview still shows the deleted text until the conversation
        // row is refreshed too.
        if ($message->conversation->last_message?->id === $message->id) {
            broadcast(new ConversationUpdated($message->conversation->load('contact')));
        }
    }

    /**
     * whatsmeow marshals the proto enum as its *number* in production payloads
     * (REVOKE is 0) and as its name in some builds, so both are accepted. A
     * marshaller that omits zero values leaves REVOKE with no `type` at all —
     * hence the last resort: a protocol node holding nothing but another
     * message's key is a revoke and nothing else.
     */
    private function isRevoke(array $protocol): bool
    {
        $type = $protocol['type'] ?? null;

        if (is_string($type)) {
            return strtoupper($type) === 'REVOKE';
        }

        if (is_int($type)) {
            return $type === self::PROTOCOL_TYPE_REVOKE;
        }

        return $type === null
            && array_keys(array_filter($protocol, fn ($node) => $node !== null)) === ['key'];
    }

    /**
     * The id inside a proto MessageKey. whatsmeow names the field `ID`; the
     * lowercase spellings are there in case a build marshals it differently.
     */
    private function messageKeyId(array $key): ?string
    {
        $id = $key['ID'] ?? $key['id'] ?? $key['Id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * A 👍 on an existing message. `Message.reactionMessage` carries the target
     * in `key.ID` and the emoji in `text`; an **empty** `text` is WhatsApp's
     * "reaction removed".
     *
     * `key.participant` names who sent the *target* message, not who reacted —
     * the reactor is in Info.Sender/SenderAlt, same as any other event.
     */
    private function handleReaction(Connection $connection, array $event): void
    {
        $info = $event['Info'] ?? [];
        $reaction = $event['Message']['reactionMessage'] ?? [];
        $targetExternalId = $reaction['key']['ID'] ?? null;
        $emoji = $reaction['text'] ?? '';
        $isFromMe = $info['IsFromMe'] ?? false;

        if (! $targetExternalId) {
            Log::warning('WhatsappApiwayHandler: reaction without a target', [
                'connection_id' => $connection->id,
                'message_id' => $info['ID'] ?? null,
            ]);

            return;
        }

        $target = Message::whereHas('conversation', fn ($q) => $q->where('connection_id', $connection->id))
            ->where('external_id', $targetExternalId)
            ->first();

        if (! $target) {
            // Reacting to a message older than this connection's history.
            Log::info('WhatsappApiwayHandler: reaction target not found', [
                'connection_id' => $connection->id,
                'target_external_id' => $targetExternalId,
            ]);

            return;
        }

        $senderType = $isFromMe ? SenderType::Outgoing : SenderType::Incoming;
        $reactor = null;

        // In a group the reactor has to be part of the key: several members
        // react to the same message, and keying on sender_type alone would
        // make each new reaction overwrite the previous member's.
        if (! $isFromMe && $target->conversation->isGroup()) {
            $senderJids = [$info['SenderAlt'] ?? null, $info['Sender'] ?? null];
            $reactorPhone = $this->resolvePhoneFromJids($connection, $senderJids);

            if (! $reactorPhone) {
                Log::warning('WhatsappApiwayHandler: group reaction without an identifiable sender', [
                    'target_external_id' => $targetExternalId,
                    'lid' => $this->lidFromJids($senderJids),
                ]);

                return;
            }

            $reactor = Contact::createFromExternalData(
                $connection,
                $reactorPhone,
                ($info['PushName'] ?? null) ?: $reactorPhone,
                $reactorPhone,
            );
            $this->rememberLid($reactor, $this->lidFromJids($senderJids));
        }

        $key = [
            'message_id' => $target->id,
            'sender_type' => $senderType,
            'contact_id' => $reactor?->id,
        ];

        if ($emoji === '' || $emoji === null) {
            MessageReaction::where($key)->delete();
        } else {
            MessageReaction::updateOrCreate($key, ['emoji' => $emoji]);
        }

        broadcast(new MessageUpdated($target->fresh()->load('reactions.contact')));
    }

    /**
     * GroupInfo (subject changed) / JoinedGroup (we entered a group) events —
     * the only places whatsmeow surfaces the group subject. Shapes differ:
     * GroupInfo nests the new subject under Name.Name; JoinedGroup embeds
     * types.GroupName so Name is a flat string.
     */
    private function handleGroupMetadata(Connection $connection, array $event): void
    {
        $groupJid = $event['JID'] ?? null;

        $name = $event['Name'] ?? null;
        $title = is_array($name) ? ($name['Name'] ?? null) : (is_string($name) ? $name : null);

        if (! $groupJid || ! $title) {
            return;
        }

        $conversation = GroupConversationService::rename($connection, $groupJid, $title);

        if ($conversation) {
            broadcast(new ConversationUpdated($conversation->load('contact')));
        }
    }

    /**
     * whatsmeow announces avatar changes with a Picture event carrying the
     * subject's JID and a Remove flag — for a person, a group, or our own
     * number. The new image itself is not included, so a change means re-read
     * it through the resolver; a removal is applied straight away.
     *
     * Only contacts we already know are touched: a Picture event is no reason
     * to materialise a contact we have never exchanged a message with.
     */
    private function handlePictureChange(Connection $connection, array $event): void
    {
        $jid = $event['JID'] ?? null;

        if (! $jid) {
            return;
        }

        if (str_ends_with($jid, '@g.us')) {
            $externalId = $jid;
        } else {
            $externalId = $this->resolvePhoneFromJids($connection, [$jid]);
        }

        if (! $externalId) {
            return;
        }

        $contact = Contact::where('tenant_id', $connection->tenant_id)
            ->where('external_id', $externalId)
            ->first();

        if (! $contact) {
            return;
        }

        if ($event['Remove'] ?? false) {
            app(ContactPhotoSyncer::class)->clear($contact);

            return;
        }

        SyncContactPhoto::dispatchForced($contact, $connection);
    }

    /**
     * Session events: something happened to the connection between this
     * number and WhatsApp. Final ones (logged out, paired, back online) are
     * checked in seconds; a plain disconnect after a minute, since whatsmeow
     * reconnects on its own. Matched loosely — whatsmeow names them
     * "LoggedOut", the core's connection history "logged_out".
     */
    private const CONNECTION_EVENTS = [
        'connected' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'pairsuccess' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'paired' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'loggedout' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'streamreplaced' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'temporaryban' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'clientoutdated' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'keepaliverestored' => SyncApiwayConnectionStatus::DELAY_FINAL,
        'disconnected' => SyncApiwayConnectionStatus::DELAY_TRANSIENT,
        'connectfailure' => SyncApiwayConnectionStatus::DELAY_TRANSIENT,
        'streamerror' => SyncApiwayConnectionStatus::DELAY_TRANSIENT,
        'keepalivetimeout' => SyncApiwayConnectionStatus::DELAY_TRANSIENT,
    ];

    /** Seconds before checking the status after this event, or null when it is not a session event. */
    private static function connectionEventDelay(string $type): ?int
    {
        return self::CONNECTION_EVENTS[strtolower(str_replace(['_', '-', ' '], '', $type))] ?? null;
    }

    /**
     * One step of a call, as whatsmeow reports it.
     *
     * Mostly inbound calls: `CallOffer` is emitted when the linked account
     * *receives* a call. The exception is a call the flow placed (the Call
     * node): its note is written when the core accepts the call, so an event
     * whose `CallID` already has an outgoing note is that call answering,
     * declining or ending — and it is read as such, not as a customer ringing.
     * Ringing, accepted and ended all rewrite the one note CallLog keys on
     * `CallID`.
     */
    /**
     * `{JID, Action: {fullName, firstName, pnJID?, lidJID?}}` — the name the
     * seller gave a customer on the phone. Saved by PhoneBookContacts, which
     * holds the rules (no duplicates, manual > address book > push name).
     */
    private function handleAddressBookContact(Connection $connection, array $event): void
    {
        $action = is_array($event['Action'] ?? null) ? $event['Action'] : [];
        $jids = [
            $action['pnJID'] ?? $action['PnJID'] ?? null,
            $action['lidJID'] ?? $action['LidJID'] ?? null,
            $event['JID'] ?? null,
        ];

        // Only a user JID is a number — never a group's or a `@lid`.
        $phoneJid = collect($jids)->first(fn ($jid) => is_string($jid) && str_ends_with($jid, '@s.whatsapp.net'));
        $phone = $this->extractPhone($phoneJid);
        $lid = $this->lidFromJids($jids);

        $name = trim((string) ($action['fullName'] ?? $action['FullName'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($action['firstName'] ?? $action['FirstName'] ?? ''));
        }

        // A lead whose thread is keyed by the @lid moves to the number first,
        // so the address book renames that contact instead of adding a twin.
        if ($phone !== null) {
            $this->adoptLidThread($connection, $phone, $lid);
        }

        $outcome = app(PhoneBookContacts::class)->save($connection, $phone, $lid, $name);

        Log::info('WhatsappApiwayHandler: address book contact', [
            'connection_id' => $connection->id,
            'outcome' => $outcome,
            'identified_by' => $phone !== null ? 'phone' : ($lid !== null ? 'lid' : 'none'),
        ]);

        // The entry may be the first event to tie this `@lid` to a number, and
        // a customer's opening message held for that is delivered now.
        if ($outcome !== PhoneBookContacts::IGNORED && $phone !== null && $lid !== null) {
            $this->replayParked($connection, $lid);
        }
    }

    private function handleCallEvent(Connection $connection, string $type, array $event): void
    {
        // Media negotiation and latency probes. They say nothing a reader wants
        // in a thread, and are matched here only to keep them out of the
        // unhandled-event log.
        if (in_array($type, ['CallPreAccept', 'CallTransport', 'CallRelayLatency', 'UnknownCallEvent'], true)) {
            return;
        }

        // A call the flow placed. Found by its id, not through a phone number:
        // on these events `From` may be either end of the line.
        $callId = $event['CallID'] ?? $event['callId'] ?? null;
        $note = is_string($callId) && $callId !== '' ? CallLog::find($connection, $callId) : null;

        if ($type === 'CallResult') {
            $this->outgoingCallResult($connection, (string) $callId, $note, $event);

            return;
        }

        if ($note && CallLog::isOutgoing($note)) {
            $this->outgoingCallEvent($note, $type, $event);

            return;
        }

        // A group call rings for everyone at once and belongs to no one-to-one
        // thread. Groups never carry flows or AI here either — same reasoning.
        if (($event['Type'] ?? null) === 'group') {
            Log::info('WhatsappApiwayHandler: ignoring group call', [
                'connection_id' => $connection->id,
                'call_id' => $event['CallID'] ?? null,
            ]);

            return;
        }

        $phone = $this->resolvePhoneFromJids($connection, [
            $event['From'] ?? null,
            $event['CallCreator'] ?? null,
        ]);

        if (! $callId || ! $phone) {
            // Same trap as a `@lid`-only message re-delivery: keying a thread
            // off an opaque handle would create one nobody can reply in.
            Log::warning('WhatsappApiwayHandler: unresolvable call', [
                'connection_id' => $connection->id,
                'type' => $type,
                'call_id' => $callId,
                'from' => $event['From'] ?? null,
            ]);

            return;
        }

        $at = $this->parseTimestamp($event['Timestamp'] ?? null);

        match ($type) {
            'CallOffer', 'CallOfferNotice' => CallLog::record(
                $connection, $phone, null, $callId, CallLog::RINGING, $at
            ),

            // Picked up on the linked phone — the only device that can answer.
            // The accept time is kept because the terminate below is the only
            // place a length can come from: whatsmeow reports no duration.
            'CallAccept' => CallLog::record(
                $connection, $phone, null, $callId, CallLog::ONGOING, $at, null,
                ['accepted_at' => $at->toIso8601String()],
            ),

            'CallTerminate' => $this->callTerminated($connection, $event, $phone, $callId, $at),

            // The caller gave up before anyone answered — from this side that
            // is a missed call, not a declined one.
            'CallReject' => CallLog::record(
                $connection, $phone, null, $callId, CallLog::MISSED, $at, null, ['reason' => 'caller_cancelled']
            ),

            default => Log::info('WhatsappApiwayHandler: unhandled call event', [
                'connection_id' => $connection->id,
                'type' => $type,
                'call_id' => $callId,
            ]),
        };
    }

    /**
     * The call is over. whatsmeow's `Reason` is all we get — there is no
     * duration in the event, so a length exists only when we also saw the
     * accept and can measure between the two.
     */
    private function callTerminated(Connection $connection, array $event, string $phone, string $callId, Carbon $at): void
    {
        $reason = strtolower((string) ($event['Reason'] ?? ''));
        $acceptedAt = data_get(CallLog::find($connection, $callId)?->meta, 'call.accepted_at');
        $seconds = $acceptedAt ? (int) abs(Carbon::parse($acceptedAt)->diffInSeconds($at)) : null;

        $code = match (true) {
            $reason === 'rejected_elsewhere' => CallLog::DECLINED,
            $seconds !== null => CallLog::ANSWERED,
            // Answered on a device whose accept we never saw: it happened, we
            // just cannot say for how long.
            $reason === 'accepted_elsewhere' => CallLog::ENDED,
            // `timeout`, or a reason whatsmeow has not named yet.
            default => CallLog::MISSED,
        };

        CallLog::record($connection, $phone, null, $callId, $code, $at, $seconds, array_filter([
            'reason' => $reason ?: null,
        ]));
    }

    /**
     * whatsmeow's own events for a call the flow placed: the customer picking
     * up, declining, or the line closing.
     *
     * From this end a rejection is the customer declining, not a caller giving
     * up — the opposite of what the same event means on an incoming call.
     */
    private function outgoingCallEvent(Message $note, string $type, array $event): void
    {
        $at = $this->parseTimestamp($event['Timestamp'] ?? null);

        $code = match ($type) {
            'CallAccept' => CallLog::ONGOING,
            'CallReject' => CallLog::DECLINED,
            'CallTerminate' => null,
            // Offers and notices are our own call ringing out — nothing new.
            default => false,
        };

        if ($code === false) {
            return;
        }

        if ($code === CallLog::ONGOING) {
            CallLog::progress($note, $code, null, ['accepted_at' => $at->toIso8601String()]);

            return;
        }

        $seconds = null;

        if ($code === null) {
            $reason = strtolower((string) ($event['Reason'] ?? ''));
            $acceptedAt = data_get($note->meta, 'call.accepted_at');
            $seconds = $acceptedAt ? (int) abs(Carbon::parse($acceptedAt)->diffInSeconds($at)) : null;

            $code = match (true) {
                $seconds !== null => CallLog::ANSWERED,
                str_contains($reason, 'reject') => CallLog::DECLINED,
                $reason === 'accepted_elsewhere' => CallLog::ENDED,
                default => CallLog::MISSED,
            };
        }

        CallLog::progress($note, $code, $seconds);

        // The call is over: the flow that is waiting on it can move on now.
        $this->callEnded($note, self::callStatusFor($code));
    }

    /**
     * The core's own word on how a call it placed ended — the event its
     * `call/make` contract promises (see apiway-call-endpoint.md). The one
     * event that ends the flow's wait when whatsmeow's do not reach us.
     */
    private function outgoingCallResult(Connection $connection, string $callId, ?Message $note, array $event): void
    {
        if (! $note || ! CallLog::isOutgoing($note)) {
            // A call placed from somewhere else on the same number.
            Log::info('WhatsappApiwayHandler: result for a call no flow placed', [
                'connection_id' => $connection->id,
                'call_id' => $callId,
            ]);

            return;
        }

        $status = CallNodes::statusFromCore($event['Status'] ?? $event['status'] ?? null);
        $talk = $event['TalkSeconds'] ?? $event['talkSeconds'] ?? null;
        $seconds = is_numeric($talk) ? max(0, (int) $talk) : null;

        $code = match ($status) {
            // Answered, but without a length to show: the same note an
            // incoming call answered elsewhere gets.
            CallNodes::STATUS_ANSWERED => $seconds !== null ? CallLog::ANSWERED : CallLog::ENDED,
            CallNodes::STATUS_REJECTED => CallLog::DECLINED,
            default => CallLog::MISSED,
        };

        CallLog::progress($note, $code, $seconds, array_filter([
            'result' => $status,
            'audio_played' => isset($event['AudioPlayed']) ? (bool) $event['AudioPlayed'] : null,
        ], fn ($value) => $value !== null));

        $this->callEnded($note, $status);
    }

    /** Hand the end of the call to the flow waiting on it, if one still is. */
    private function callEnded(Message $note, string $status): void
    {
        $callId = (string) data_get($note->meta, 'call.id', '');

        if ($callId === '' || ! $note->conversation) {
            return;
        }

        (new FlowExecutor)->callEnded($note->conversation, $callId, $status);
    }

    /** What a final note state means for {{call_status}}. */
    private static function callStatusFor(string $code): string
    {
        return match ($code) {
            CallLog::ANSWERED, CallLog::ENDED => CallNodes::STATUS_ANSWERED,
            CallLog::DECLINED => CallNodes::STATUS_REJECTED,
            default => CallNodes::STATUS_NO_ANSWER,
        };
    }

    /**
     * Status posts (`status@broadcast`) and broadcast lists (`<id>@broadcast`)
     * both live on the `@broadcast` server.
     */
    private function isBroadcastChat(?string $chatJid): bool
    {
        return $chatJid !== null && str_ends_with($chatJid, '@broadcast');
    }

    /**
     * True when the Message node holds only the keys in self::ENVELOPE_KEYS —
     * no conversation, media, location or any other renderable node.
     */
    private function isEnvelopeOnly(array $message): bool
    {
        $present = array_keys(array_filter($message, fn ($node) => $node !== null));

        return array_diff($present, self::ENVELOPE_KEYS) === [];
    }

    /**
     * Placeholder name for a group we only know by JID:
     * "555491607349-1623173607@g.us" → "555491607349-1623173607".
     */
    private function groupFallbackTitle(string $groupJid): string
    {
        return explode('@', $groupJid)[0];
    }

    /**
     * Delivery / read receipts. whatsmeow Type: "" or "delivered" → delivered;
     * "read"/"read-self"/"played" → read.
     */
    private function handleReceipt(Connection $connection, array $event)
    {
        $ids = $event['MessageIDs'] ?? [];
        $type = strtolower((string) ($event['Type'] ?? ''));
        $column = in_array($type, ['read', 'read-self', 'played'], true) ? 'read_at'
            : (in_array($type, ['', 'delivered', 'delivery'], true) ? 'delivery_at' : null);

        if (! $column || empty($ids)) {
            Log::info('WhatsappApiwayHandler: receipt ignored', ['type' => $type, 'ids' => $ids]);

            return;
        }

        // Same offset trap as message timestamps — receipts feed read_at/delivery_at.
        $timestamp = $this->parseTimestamp($event['Timestamp'] ?? null);

        foreach ($ids as $externalId) {
            $message = Message::whereHas('conversation', fn ($q) => $q->where('connection_id', $connection->id))
                ->where('external_id', $externalId)
                ->where('sender_type', SenderType::Outgoing)
                ->first();

            if ($message && $message->{$column} === null) {
                $message->update([$column => $timestamp]);
                broadcast(new MessageUpdated($message));
            }
        }
    }

    // --- ChatHandlerInterface (operate on the whatsmeow `event` object) ------

    public function getConversationId(array $event): ?string
    {
        return $this->getContactExternalId($event);
    }

    public function getMessageId(array $event): ?string
    {
        return $event['Info']['ID'] ?? null;
    }

    /**
     * The id WhatsApp names when this message quotes an earlier one. whatsmeow
     * puts `contextInfo.stanzaID` inside whichever node carries the content
     * (extendedTextMessage, imageMessage, documentWithCaptionMessage.message
     * .documentMessage, …), so the nodes are searched rather than listed.
     */
    public function quotedMessageExternalId(array $event): ?string
    {
        return $this->findStanzaId($event['Message'] ?? [], 0);
    }

    private function findStanzaId(array $node, int $depth): ?string
    {
        if ($depth > 3) {
            return null;
        }

        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if ($key === 'contextInfo') {
                $id = $value['stanzaID'] ?? $value['stanzaId'] ?? null;

                if (is_string($id) && $id !== '') {
                    return $id;
                }

                continue;
            }

            // A quoted message carries contextInfo of its own (the message it
            // in turn quoted); that one is not ours.
            if ($key === 'quotedMessage') {
                continue;
            }

            if (($found = $this->findStanzaId($value, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The local row the quote points at, within this thread only (same rule as
     * every other channel). A quote of something we never stored — a message
     * from before the instance was linked, or from a closed earlier thread —
     * stays unlinked rather than guessed.
     */
    private function repliedMessageId(Conversation $conversation, array $event): ?int
    {
        $externalId = $this->quotedMessageExternalId($event);

        if ($externalId === null) {
            return null;
        }

        return $conversation->messages()
            ->where('external_id', $externalId)
            ->orderBy('id')
            ->value('id');
    }

    public function getMessageBody(array $event): ?string
    {
        $m = $event['Message'] ?? [];

        return $m['conversation']
            ?? $m['extendedTextMessage']['text']
            ?? $m['imageMessage']['caption']
            ?? $m['videoMessage']['caption']
            ?? $m['documentMessage']['caption']
            ?? $m['documentWithCaptionMessage']['message']['documentMessage']['caption']
            // A contact card has no text of its own, but everything that reads
            // a message as words — the conversation-list preview, a flow
            // waiting on a reply, a copied thread, search — has only `body` to
            // work with. The names on the card are the closest honest answer.
            ?? $this->contactNames($m)
            // A tapped button is the customer answering in words they did not
            // have to type: the label is what they said.
            ?? (ButtonReply::from($m)['title'] ?? null)
            ?? null;
    }

    /**
     * "John Doe" for one shared card, "John Doe, Jane Roe" for several. Null
     * when this isn't a contact message at all.
     */
    private function contactNames(array $message): ?string
    {
        $names = array_values(array_filter(array_column(VCard::cardsFromWhatsmeow($message), 'name')));

        return $names === [] ? null : implode(', ', $names);
    }

    public function getMessageType(array $event): MessageType
    {
        $m = $event['Message'] ?? [];

        return match (true) {
            isset($m['conversation']), isset($m['extendedTextMessage']) => MessageType::Text,
            // Stored as the text it reads as; the tapped id stays in `meta`,
            // where the flow engine looks for it.
            ButtonReply::from($m) !== null => MessageType::Text,
            isset($m['imageMessage']) => MessageType::Image,
            isset($m['videoMessage']) => MessageType::Video,
            isset($m['audioMessage']) => MessageType::Audio,
            isset($m['documentMessage']), isset($m['documentWithCaptionMessage']) => MessageType::Document,
            isset($m['stickerMessage']) => MessageType::Sticker,
            isset($m['locationMessage']) => MessageType::Location,
            isset($m['contactMessage']), isset($m['contactsArrayMessage']) => MessageType::Contact,
            default => MessageType::Unsupported,
        };
    }

    public function getMessageSentAt(array $event): Carbon
    {
        return $this->parseTimestamp($event['Info']['Timestamp'] ?? null);
    }

    /**
     * whatsmeow emits RFC3339 carrying the host's UTC offset (e.g.
     * `2026-07-21T10:34:28-03:00`). Carbon keeps that offset, and Eloquent then
     * writes the *wall clock* — so `10:34:28` landed in a UTC column while a
     * message sent from the panel at the same instant stored `13:34:28` via
     * now(). Same conversation, timestamps 3 hours apart, order scrambled.
     *
     * Normalising to the app timezone puts every source on one clock.
     */
    private function parseTimestamp(?string $timestamp): Carbon
    {
        if (! $timestamp) {
            return Carbon::now();
        }

        try {
            return Carbon::parse($timestamp)->setTimezone(config('app.timezone'));
        } catch (\Throwable $exception) {
            Log::warning('WhatsappApiwayHandler: unparseable timestamp, falling back to now()', [
                'timestamp' => $timestamp,
                'error' => $exception->getMessage(),
            ]);

            return Carbon::now();
        }
    }

    public function getContactName(array $event): ?string
    {
        return $event['Info']['PushName'] ?? null;
    }

    public function getContactUsername(array $event): ?string
    {
        return $this->getContactExternalId($event);
    }

    public function getContactExternalId(array $event): ?string
    {
        return $this->phoneFromJids($this->partnerJids($event));
    }

    /**
     * The partner's `@lid`, normalised to `<user>@lid` (device id stripped) so
     * it matches how `contacts.lid` stores the alias.
     */
    public function getContactLid(array $event): ?string
    {
        return $this->lidFromJids($this->partnerJids($event));
    }

    /**
     * The conversation partner's JIDs, best identity first. Direction matters:
     * incoming (IsFromMe=false) → the sender, phone in SenderAlt; outgoing
     * (IsFromMe=true) → the recipient, phone in RecipientAlt.
     */
    private function partnerJids(array $event): array
    {
        $info = $event['Info'] ?? [];

        if ($info['IsFromMe'] ?? false) {
            return [$info['RecipientAlt'] ?? null, $info['Chat'] ?? null];
        }

        return [$info['SenderAlt'] ?? null, $info['Sender'] ?? null, $info['Chat'] ?? null];
    }

    /**
     * The first candidate that is a real phone JID. A bare `@lid` is skipped:
     * it is an opaque handle, not a number, so it can neither key an identity
     * nor be used as a send target.
     */
    private function phoneFromJids(array $jids): ?string
    {
        foreach ($jids as $jid) {
            if (! $this->isLidJid($jid) && ($phone = $this->extractPhone($jid)) !== null) {
                return $phone;
            }
        }

        return null;
    }

    private function lidFromJids(array $jids): ?string
    {
        foreach ($jids as $jid) {
            if ($this->isLidJid($jid) && ($user = $this->extractPhone($jid)) !== null) {
                return $user.'@lid';
            }
        }

        return null;
    }

    /**
     * The partner's phone number — the only identity a conversation may be
     * keyed by, since it doubles as the send target.
     *
     * whatsmeow re-delivers a message it first failed to decrypt (the event
     * carries `UnavailableRequestID`) with a STRIPPED Info block: no
     * SenderAlt, no PushName, no Type — only the `@lid`. Taking that `@lid` as
     * an identity forked the customer into a second contact and a second,
     * unrepliable conversation, minutes after the good copy had already
     * landed (prod 19445/19446, 19525/19526, 19560/19562). So a `@lid`-only
     * event is resolved through the alias recorded when both were visible.
     */
    private function resolvePhoneFromJids(Connection $connection, array $jids): ?string
    {
        if (($phone = $this->phoneFromJids($jids)) !== null) {
            return $phone;
        }

        $lid = $this->lidFromJids($jids);

        if ($lid === null) {
            return null;
        }

        // A contact still keyed by the @lid itself (lidThreadKey) is no number.
        return Contact::where('tenant_id', $connection->tenant_id)
            ->where('lid', $lid)
            ->where('external_id', 'not like', '%@lid')
            ->value('external_id');
    }

    /**
     * Hold a message whose sender is only a `@lid` nobody here has seen with a
     * number. False when it was already held, or already stored.
     */
    private function park(Connection $connection, string $lid, string $messageId, array $event): bool
    {
        if ($this->alreadyStored($connection, $messageId)) {
            return false;
        }

        ParkedInboundMessage::where('created_at', '<', now()->subDays(ParkedInboundMessage::RETENTION_DAYS))->delete();

        return ParkedInboundMessage::firstOrCreate(
            ['connection_id' => $connection->id, 'message_id' => $messageId],
            ['lid' => $lid, 'payload' => $event],
        )->wasRecentlyCreated;
    }

    /**
     * Deliver what was held for this `@lid`, now that a contact carries it.
     * Each row is claimed before it is handled, so two webhooks arriving
     * together cannot both store it.
     */
    private function replayParked(Connection $connection, ?string $lid): void
    {
        if ($lid === null) {
            return;
        }

        $parked = ParkedInboundMessage::where('connection_id', $connection->id)
            ->where('lid', $lid)
            ->whereNull('replayed_at')
            ->where('created_at', '>=', now()->subHours(ParkedInboundMessage::REPLAY_WINDOW_HOURS))
            ->orderBy('id')
            ->get();

        foreach ($parked as $row) {
            $claimed = ParkedInboundMessage::whereKey($row->id)
                ->whereNull('replayed_at')
                ->update(['replayed_at' => now()]);

            if (! $claimed) {
                continue;
            }

            Log::info('WhatsappApiwayHandler: replaying a parked message', [
                'connection_id' => $connection->id,
                'message_id' => $row->message_id,
                'lid' => $lid,
            ]);

            try {
                $this->handleReceived($connection, $row->payload, replayed: true);
            } catch (\Throwable $th) {
                Log::error('WhatsappApiwayHandler: failed to replay a parked message', [
                    'message_id' => $row->message_id,
                    'error' => $th->getMessage(),
                ]);
            }
        }
    }

    /**
     * Record the `@lid` alias the first time an event shows both identities,
     * so a later `@lid`-only re-delivery still resolves to this contact.
     */
    private function rememberLid(Contact $contact, ?string $lid): void
    {
        if ($lid !== null && $contact->lid !== $lid) {
            $contact->update(['lid' => $lid]);
        }
    }

    /**
     * The `@lid` as a thread key, for a lead nobody here has seen with a number
     * yet — an ads lead often arrives that way, and waiting for the number
     * (park) kept the lead without a thread or a flow for hours. The core sends
     * to a `@lid` as to a number, so the thread is repliable and the flow greets
     * at once; contact and thread move to the number as soon as an event names
     * it (adoptLidThread). APIWAY_LID_THREADS=false goes back to waiting.
     */
    private function lidThreadKey(?string $lid): ?string
    {
        return $lid !== null && config('services.apiway.lid_threads', true) ? $lid : null;
    }

    /**
     * A contact and thread keyed by a `@lid` (lidThreadKey) move to the number
     * the moment an event names it — the identity everything else in the app
     * keys on — so the customer keeps one thread and replies go to the number.
     * If the number already has a contact, that contact takes the threads over
     * (only the threads: anything else filed under the stand-in stays there).
     */
    private function adoptLidThread(Connection $connection, string $phone, ?string $lid): void
    {
        if ($lid === null) {
            return;
        }

        $standIn = Contact::where('tenant_id', $connection->tenant_id)->where('external_id', $lid)->first();

        if (! $standIn) {
            return;
        }

        $owner = DB::transaction(function () use ($connection, $phone, $lid, $standIn) {
            $owner = Contact::where('tenant_id', $connection->tenant_id)
                ->where('external_id', $phone)
                ->lockForUpdate()
                ->first();

            if ($owner) {
                Conversation::where('contact_id', $standIn->id)->update(['contact_id' => $owner->id]);
                $standIn->update(['lid' => null]);
                ContactConnections::link($owner, $connection);
            } else {
                $owner = $standIn;
                $owner->update(array_filter([
                    'external_id' => $phone,
                    'username' => $phone,
                    // The @lid stood in for a name nobody gave; the number reads better.
                    'name' => $owner->name === $lid ? $phone : null,
                ]));
            }

            $this->rememberLid($owner, $lid);
            Conversation::where('contact_id', $owner->id)->where('external_id', $lid)->update(['external_id' => $phone]);

            return $owner;
        });

        Log::info('WhatsappApiwayHandler: @lid thread now keyed by the number', [
            'connection_id' => $connection->id,
            'contact_id' => $owner->id,
            'merged_into_existing' => $owner->id !== $standIn->id,
        ]);

        Conversation::where('contact_id', $owner->id)
            ->where('external_id', $phone)
            ->whereIn('status', [ConversationStatus::Active, ConversationStatus::Pending, ConversationStatus::AiHandling])
            ->get()
            ->each(fn (Conversation $conversation) => broadcast(new ConversationUpdated($conversation->load('contact'))));
    }

    private function isUndecryptable(array $event): bool
    {
        return ($event[self::UNDECRYPTABLE_FLAG] ?? false) === true;
    }

    /**
     * The readable copy of a message stored as a placeholder (handle(),
     * UndecryptableMessage) arrived: its content goes into that same row. The
     * flow hears it — unless the placeholder opened the thread: the flow
     * already greeted that opening, and this is its text, not an answer.
     * False when there is no placeholder for this ID.
     */
    private function fillPlaceholder(Connection $connection, string $messageId, array $event): bool
    {
        $placeholder = Message::whereHas('conversation', fn ($q) => $q->where('connection_id', $connection->id))
            ->where('external_id', $messageId)
            ->where('sender_type', SenderType::Incoming)
            ->first();

        if (! $placeholder || ! $this->isUndecryptable($placeholder->meta ?? [])) {
            return false;
        }

        // The copy may be a stripped re-delivery (no SenderAlt, no PushName):
        // the placeholder's Info stays wherever the copy has nothing.
        $info = array_merge(
            $placeholder->meta['Info'] ?? [],
            array_filter($event['Info'] ?? [], fn ($value) => $value !== null && $value !== ''),
        );
        $meta = array_merge($event, ['Info' => $info]);
        unset($meta[self::UNDECRYPTABLE_FLAG]);

        $type = $this->getMessageType($event);
        $body = $this->getMessageBody($event);

        $filled = DB::transaction(function () use ($placeholder, $type, $body, $meta) {
            $row = Message::whereKey($placeholder->id)->lockForUpdate()->first();

            // Two copies racing: the first one fills it, the second is a duplicate.
            if (! $row || ! $this->isUndecryptable($row->meta ?? [])) {
                return null;
            }

            $row->update([
                'message_type' => $type,
                'body' => $body,
                'replied_message_id' => $this->repliedMessageId($row->conversation, $meta),
                'meta' => $meta,
            ]);

            return $row;
        });

        if (! $filled) {
            return true;
        }

        if (in_array($type, self::MEDIA_TYPES, true)) {
            DownloadInboundMedia::dispatchFor($filled);
        }

        broadcast(new MessageUpdated($filled));
        broadcast(new ConversationUpdated($filled->conversation->load('contact')));

        $openedThread = $filled->conversation->messages()
            ->where('sender_type', SenderType::Incoming)
            ->orderBy('id')
            ->value('id') === $filled->id;

        Log::info('WhatsappApiwayHandler: placeholder filled in', [
            'connection_id' => $connection->id,
            'message_id' => $messageId,
            'opened_thread' => $openedThread,
        ]);

        if (! $openedThread) {
            try {
                FlowRunner::resume($filled->conversation, $body ?? '');
            } catch (\Throwable $th) {
                Log::error('WhatsappApiwayHandler: failed to resume flow', ['error' => $th->getMessage()]);
            }
        }

        return true;
    }

    private function isLidJid(?string $jid): bool
    {
        return $jid !== null && str_ends_with($jid, '@lid');
    }

    /**
     * Normalise a WhatsApp JID to its bare user id.
     * "6282122787699:73@s.whatsapp.net" → "6282122787699"; "123@lid" → "123".
     */
    private function extractPhone(?string $jid): ?string
    {
        if (! $jid) {
            return null;
        }

        $user = explode('@', $jid)[0];   // strip server
        $user = explode(':', $user)[0];  // strip device id
        $user = explode('.', $user)[0];  // strip any agent suffix

        return $user !== '' ? $user : null;
    }

    /**
     * Has this message already been stored on this connection? whatsmeow can
     * re-deliver one message minutes later, and the copies need not resolve to
     * the same conversation — so this check cannot be conversation-scoped.
     */
    private function alreadyStored(Connection $connection, string $messageId): bool
    {
        return Message::whereHas('conversation', fn ($q) => $q->where('connection_id', $connection->id))
            ->where('external_id', $messageId)
            ->exists();
    }

    // --- Media -------------------------------------------------------------

    /**
     * Download the encrypted WhatsApp media from the CDN URL in the webhook and
     * decrypt it locally (HKDF-SHA256 + AES-256-CBC) — the standard WhatsApp
     * media scheme. Everything needed is in the payload, so this doesn't depend
     * on API Way's (undocumented) download-media response shape.
     */
    /**
     * Queue-side entry point: the whatsmeow event was stored on the message,
     * and it carries the CDN URL plus the media key — everything the decrypt
     * needs, with no second call to API Way.
     */
    public function downloadMedia(Message $message): void
    {
        $this->handleMediaMessage($message, $message->meta ?? [], $message->message_type);
    }

    private function handleMediaMessage(Message $message, array $event, MessageType $type): void
    {
        $node = $this->getMediaNode($event, $type);
        $url = $node['URL'] ?? null;
        $mediaKeyB64 = $node['mediaKey'] ?? null;
        $mimetype = $node['mimetype'] ?? null;

        if (! $node || ! $url || ! $mediaKeyB64 || ! $mimetype) {
            Log::warning('WhatsappApiwayHandler: missing media data', ['message_id' => $message->id]);
            $message->update(['error' => 'Missing media data']);

            return;
        }

        try {
            $enc = Http::timeout(120)->get($url);
            if ($enc->failed()) {
                $message->update(['error' => 'Failed to download media']);

                return;
            }

            $plain = $this->decryptWhatsappMedia($enc->body(), base64_decode($mediaKeyB64), $type);
            if ($plain === null) {
                $message->update(['error' => 'Failed to decrypt media']);

                return;
            }

            $originalName = $node['fileName'] ?? $node['FileName'] ?? $node['title'] ?? $node['Title'] ?? null;

            $path = MediaFilename::path(
                'media',
                (string) $message->id,
                $originalName,
                $this->extensionFromMime($mimetype),
                $type->value,
            );
            MediaStorage::disk()->put($path, $plain);

            $updates = ['attachment' => $path];

            // The pristine name travels in meta; the path carries the ASCII copy.
            if (is_string($originalName) && trim($originalName) !== '') {
                $updates['meta'] = array_merge($message->meta ?? [], ['filename' => $originalName]);
            }

            $message->update($updates);

            Log::info('WhatsappApiwayHandler: media downloaded', ['message_id' => $message->id, 'path' => $path]);
        } catch (\Throwable $e) {
            Log::error('WhatsappApiwayHandler: media handling failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
            $message->update(['error' => $e->getMessage()]);
        }
    }

    private function getMediaNode(array $event, MessageType $type): ?array
    {
        $m = $event['Message'] ?? [];

        return match ($type) {
            MessageType::Image => $m['imageMessage'] ?? null,
            MessageType::Video => $m['videoMessage'] ?? null,
            MessageType::Audio => $m['audioMessage'] ?? null,
            MessageType::Sticker => $m['stickerMessage'] ?? null,
            MessageType::Document => $m['documentMessage']
                ?? $m['documentWithCaptionMessage']['message']['documentMessage']
                ?? null,
            default => null,
        };
    }

    /**
     * @return string|null decrypted bytes, or null on failure
     */
    private function decryptWhatsappMedia(string $encrypted, string $mediaKey, MessageType $type): ?string
    {
        $info = match ($type) {
            MessageType::Image, MessageType::Sticker => 'WhatsApp Image Keys',
            MessageType::Video => 'WhatsApp Video Keys',
            MessageType::Audio => 'WhatsApp Audio Keys',
            MessageType::Document => 'WhatsApp Document Keys',
            default => null,
        };

        if ($info === null || strlen($mediaKey) === 0 || strlen($encrypted) <= 10) {
            return null;
        }

        // HKDF-SHA256 expand to 112 bytes: iv(16) + cipherKey(32) + macKey(32) + ref(32).
        $expanded = hash_hkdf('sha256', $mediaKey, 112, $info);
        $iv = substr($expanded, 0, 16);
        $cipherKey = substr($expanded, 16, 32);

        // The file is ciphertext + 10-byte truncated HMAC.
        $ciphertext = substr($encrypted, 0, -10);

        $plain = openssl_decrypt($ciphertext, 'aes-256-cbc', $cipherKey, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }

    private function extensionFromMime(string $mime): string
    {
        $map = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/3gpp' => '3gp',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'audio/amr' => 'amr',
            'application/pdf' => 'pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        ];

        return $map[explode(';', $mime)[0]] ?? 'bin';
    }
}
