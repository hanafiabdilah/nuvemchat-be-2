<?php

namespace App\Http\Resources;

use App\Enums\Connection\Channel;
use App\Enums\Message\AttachmentStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Message;
use App\Services\Media\MediaRetention;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\VCard;
use App\Services\Message\ViewOnce;
use App\Services\Webhook\ExternalAutomationReply;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class MessageResource extends JsonResource
{
    public bool $withoutAttachmentUrl = false;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_type' => $this->sender_type,
            'message_type' => $this->message_type,
            'body' => $this->body,
            'attachment_url' => $this->when(! $this->withoutAttachmentUrl, fn () => $this->resolveAttachmentUrl($this->attachment)
            ),
            // Only set while the file is still being fetched off the channel
            // (or after that gave up) — see App\Jobs\DownloadInboundMedia —
            // and once retention deleted it. The chat panel reads it to draw a
            // placeholder instead of a bubble pointing at nothing.
            'attachment_status' => $this->resolveAttachmentStatus(),
            'replied_message' => $this->when($this->repliedMessage, fn () => [
                'id' => $this->repliedMessage->id,
                'sender_type' => $this->repliedMessage->sender_type,
                'message_type' => $this->repliedMessage->message_type,
                'body' => $this->repliedMessage->body,
                'attachment_url' => ! $this->withoutAttachmentUrl
                    // The quoted message has its own age, so its own purge date:
                    // a reply written today does not extend the life of the
                    // photo it quotes.
                    ? $this->resolveAttachmentUrl($this->repliedMessage->attachment, $this->repliedMessage)
                    : null,
            ]),
            // The chat panel lets a reader open a reaction to see who left it
            // and when, so each one is emitted individually rather than
            // pre-aggregated by emoji — the grouping is a presentation choice.
            // `contact` is only ever set in a group, where several members can
            // react to the same message; in a private chat `sender_type`
            // already names the only two possible reactors.
            'reactions' => $this->reactions->map(fn ($reaction) => [
                'id' => $reaction->id,
                'emoji' => $reaction->emoji,
                'sender_type' => $reaction->sender_type,
                'created_at' => $reaction->created_at->timestamp,
                'contact' => $reaction->contact ? [
                    'id' => $reaction->contact->id,
                    'name' => $reaction->contact->name,
                    'photo_profile_url' => $reaction->contact->photo_profile_url,
                ] : null,
            ]),
            'sent_at' => $this->sent_at,
            'delivery_at' => $this->delivery_at,
            'read_at' => $this->read_at,
            // Why the channel refused to deliver it, when it did. Null is the
            // ordinary case; anything here means the customer never got this.
            'error' => $this->error,
            'edited_at' => $this->edited_at,
            'unsend_at' => $this->unsend_at,
            'starred_at' => $this->starred_at,
            'sender' => $this->getSenderInfo(),
            'meta' => $this->getProcessedMeta(),
            'created_at' => $this->created_at->timestamp,
            'updated_at' => $this->updated_at->timestamp,
        ];
    }

    /**
     * Resolve an attachment reference into a URL the frontend can render.
     * External attachments (media sent by URL) are stored as absolute URLs and
     * returned as-is; local storage paths get a signed temporary URL.
     *
     * The signature expires on the file's purge date rather than at some fixed
     * distance from now: the SPA caches this string in IndexedDB and never
     * re-fetches it, so a URL that outlives its file would sit there pointing
     * at a 403 with nothing to say why. See App\Services\Media\MediaRetention.
     *
     * $owner names the message the path belongs to — normally this one, but a
     * quoted message when resolving `replied_message`.
     */
    private function resolveAttachmentUrl(?string $attachment, ?Message $owner = null): ?string
    {
        return MediaRetention::signedUrl($attachment, $owner ?? $this->resource, $this->conversation);
    }

    /**
     * The stored status, or `expired` for a file whose retention window has
     * closed but which the sweep has not reached yet — the row says nothing
     * for up to an hour, while the URL above already refuses to resolve.
     */
    private function resolveAttachmentStatus(): ?AttachmentStatus
    {
        if ($this->attachment_status !== null) {
            return $this->attachment_status;
        }

        if ($this->attachment
            && ! MediaRetention::isExternal($this->attachment)
            && MediaRetention::isExpired($this->resource, $this->conversation)) {
            return AttachmentStatus::Expired;
        }

        return null;
    }

    /**
     * Resolve who/what sent this message.
     *
     * source values:
     *   - human       → sent by a logged-in agent via the UI/API
     *   - ai_flow     → sent by an AI Agent node inside a flow
     *   - static_flow → sent by a non-AI flow node (Message/Response/validation)
     *   - external    → outgoing but no tracked sender (e.g. V1 SendMessage API or legacy)
     *   - contact     → incoming message with a per-message sender (group conversations)
     */
    private function getSenderInfo(): ?array
    {
        if ($this->sender_type !== SenderType::Outgoing) {
            // Incoming: only group messages track a per-message sender; in a
            // private conversation the sender is the conversation's contact.
            if ($this->contact_id) {
                $contact = $this->contact;

                return [
                    'source' => 'contact',
                    'contact' => $contact ? [
                        'id' => $contact->id,
                        'name' => $contact->name,
                        'username' => $contact->username,
                        // The chat thread shows each member's avatar beside
                        // their first message in a run, so the sender carries
                        // its own photo — the conversation's contact is the
                        // group, not the person who wrote this.
                        'photo_profile_url' => $contact->photo_profile_url,
                    ] : null,
                ];
            }

            return null;
        }

        if ($this->sent_by_user_id) {
            $user = $this->sentByUser;

            return [
                'source' => 'human',
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    // The thread marks each of our messages with the face of
                    // whoever sent it; null falls back to their initials. The
                    // link's expiry is rounded to the month (User::avatar_url),
                    // so the same face is the same URL across the thread.
                    'avatar' => $user->avatar_url,
                ] : null,
            ];
        }

        if ($this->sent_by_ai_hub_agent_id) {
            $agent = $this->sentByAiHubAgent;
            $flow = $this->sentByFlow;

            return [
                'source' => 'ai_flow',
                'flow' => $flow ? [
                    'id' => $flow->id,
                    'name' => $flow->name,
                ] : null,
                'ai_hub_agent' => $agent ? [
                    'id' => $agent->id,
                    'name' => $agent->name,
                ] : null,
            ];
        }

        if ($this->sent_by_flow_id) {
            $flow = $this->sentByFlow;

            return [
                'source' => 'static_flow',
                'flow' => $flow ? [
                    'id' => $flow->id,
                    'name' => $flow->name,
                ] : null,
            ];
        }

        return ['source' => 'external'];
    }

    /**
     * Get processed meta based on channel and message type
     */
    private function getProcessedMeta(): ?array
    {
        // A system note belongs to the platform, not to a channel: its code +
        // params travel the same way on every connection.
        if ($this->message_type === MessageType::Info) {
            $info = $this->meta['info'] ?? null;
            $out = is_array($info) ? ['info' => $info] : [];

            // A recorded call: its file is this note's attachment, and what
            // the AI made of it rides here (CallRecordingService).
            $recording = $this->meta['call']['recording'] ?? null;
            if (is_array($recording)) {
                $out['call_recording'] = array_intersect_key($recording, array_flip([
                    'status', 'duration_seconds', 'transcript', 'summary', 'reason',
                ]));
            }

            return $out ?: null;
        }

        $channel = $this->conversation->connection->channel ?? null;

        if (! $channel) {
            return null;
        }

        $meta = match ($channel) {
            Channel::WhatsappApiway => $this->getWhatsappApiwayMeta(),
            Channel::WhatsappOfficial => $this->getWhatsappOfficialMeta(),
            Channel::Instagram => $this->getInstagramMeta(),
            Channel::Telegram => null,         // TODO: implement when needed
            Channel::Email => $this->getEmailMeta(),
            default => null,
        };

        // Merged after the channel's own meta rather than inside each branch:
        // what the AI heard in a voice note is the platform's, not the
        // channel's, and every channel that can carry audio can carry this.
        $transcription = $this->getTranscriptionMeta();

        if ($transcription !== null) {
            $meta = array_merge($meta ?? [], $transcription);
        }

        // Merged out here for the same reason: a file's name belongs to the
        // file, not to the channel that carried it, and every channel that can
        // attach one records it the same way.
        $filename = $this->getFilenameMeta();

        if ($filename !== null) {
            $meta = array_merge($meta ?? [], $filename);
        }

        // Likewise a platform fact: sent that way from here, or delivered that
        // way by WhatsApp. The thread still shows the file; the bubble says so.
        if (ViewOnce::is($this->meta)) {
            $meta = array_merge($meta ?? [], ['view_once' => true]);
        }

        // A Pix key sent as WhatsApp's own card (PixKeyNodes). Both WhatsApp
        // channels record it the same way, so it is read out here rather than
        // in each channel's branch.
        $pix = $this->getPixMeta();

        if ($pix !== null) {
            $meta = array_merge($meta ?? [], $pix);
        }

        // A tap on a button another system sent (ExternalAutomationReply).
        // Only the fact travels — the dashboard stays quiet about it and says
        // on the bubble who handled it; the prefix and id are for the log.
        if (ExternalAutomationReply::is($this->meta)) {
            $meta = array_merge($meta ?? [], ['external_automation' => true]);
        }

        // Held in API Way's anti-ban queue (ApiwaySendQueue): whether it has
        // actually gone out, and when it is due to. Named for what it is, not
        // for the provider — the bubble only needs to say the truth about it.
        $sendQueue = $this->getSendQueueMeta();

        if ($sendQueue !== null) {
            $meta = array_merge($meta ?? [], $sendQueue);
        }

        // Sent by an incident (IncidentSender): the notice, or "it is fixed".
        // The bubble says so, and which keyword made it go, so the attendant
        // who opens the thread knows the platform said it, not a colleague.
        $incident = $this->getIncidentMeta();

        if ($incident !== null) {
            $meta = array_merge($meta ?? [], ['incident' => $incident]);
        }

        // The composer's own reference for a video it handed to the queue to
        // be compressed (SendCompressedVideo): how it knows which "being
        // prepared" bubble this message replaces. Any channel can carry one.
        $clientRef = $this->meta['client_ref'] ?? null;

        if (is_string($clientRef) && $clientRef !== '') {
            $meta = array_merge($meta ?? [], ['client_ref' => $clientRef]);
        }

        return $meta;
    }

    /**
     * What the customer's Pix card showed. The copy-and-paste code built for
     * WhatsApp Official and the order reference stay on the server — the
     * bubble draws the key, the name and the amount.
     */
    /** @return array{id: int, kind: string, title: string, keyword?: string, ai?: bool}|null */
    private function getIncidentMeta(): ?array
    {
        $incident = $this->meta[\App\Services\Incident\IncidentResponder::SENT_META] ?? null;

        if (! is_array($incident) || ! isset($incident['id'], $incident['kind'])) {
            return null;
        }

        return array_filter([
            'id' => (int) $incident['id'],
            'kind' => (string) $incident['kind'],
            'title' => Str::limit((string) ($incident['title'] ?? ''), 120, ''),
            'keyword' => isset($incident['keyword']) ? (string) $incident['keyword'] : null,
            'ai' => ! empty($incident['ai']) ? true : null,
        ], fn ($value) => $value !== null);
    }

    private function getPixMeta(): ?array
    {
        $pix = $this->meta['pix'] ?? null;

        if ($this->message_type !== MessageType::Interactive || ! is_array($pix) || ! is_string($pix['key'] ?? null)) {
            return null;
        }

        return ['pix' => [
            'key_type' => $pix['key_type'] ?? null,
            'key' => $pix['key'],
            'merchant_name' => $pix['merchant_name'] ?? null,
            'amount_cents' => isset($pix['amount_cents']) ? (int) $pix['amount_cents'] : null,
            'currency' => $pix['currency'] ?? 'BRL',
        ]];
    }

    /**
     * The queue state with times as unix seconds, like every other time this
     * resource sends. The core's own error sentence stays on the server.
     */
    private function getSendQueueMeta(): ?array
    {
        $state = $this->meta[ApiwaySendQueue::META_KEY] ?? null;

        if (! is_array($state) || ! is_string($state['status'] ?? null)) {
            return null;
        }

        $unix = fn ($value) => is_string($value) && $value !== '' ? (strtotime($value) ?: null) : null;

        return ['send_queue' => [
            'status' => $state['status'],
            'scheduled_at' => $unix($state['scheduled_at'] ?? null),
            'sent_at' => $unix($state['sent_at'] ?? null),
            'error_code' => $state['error_code'] ?? null,
        ]];
    }

    /**
     * The name the file actually arrived with — accents, spaces and capitals
     * intact.
     *
     * ⚠️ This is the only pristine copy. The stored path also carries the name
     * (see MediaFilename), but transliterated to ASCII and with a uniqueness
     * suffix, because it is interpolated into paths and URLs and read back as
     * a MIME type. So the path is the durable fallback and this is the label:
     * the SPA prints this when it is here and falls back to the path when it is
     * not, which is what rows written before any of this had a name at all do.
     */
    private function getFilenameMeta(): ?array
    {
        $name = $this->meta['filename'] ?? null;

        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        // basename() because this string reaches a download attribute: a name
        // carrying a path would be the sender choosing where it lands.
        $name = basename(str_replace('\\', '/', trim($name)));

        return $name !== '' ? ['filename' => Str::limit($name, 255, '')] : null;
    }

    /**
     * What an AI run wrote down for a voice note. See
     * App\Services\AiAgentHub\AiTranscripts — the agent reading the thread
     * gets the words; the model already had them.
     */
    private function getTranscriptionMeta(): ?array
    {
        $text = $this->meta['transcription']['text'] ?? null;

        return is_string($text) && trim($text) !== ''
            ? ['transcription' => ['text' => $text]]
            : null;
    }

    /**
     * A post or reel shared into the DM. The rest of an Instagram webhook
     * never reaches the SPA, so this is the curated copy the handler wrote —
     * the link the bubble offers, plus the caption of a post we deliberately
     * did not mirror. See InstagramHandler::shareData().
     */
    private function getInstagramMeta(): ?array
    {
        if ($this->message_type !== MessageType::InstagramShare) {
            return null;
        }

        $share = $this->meta['instagram_share'] ?? null;

        return is_array($share) ? ['instagram_share' => $share] : null;
    }

    private function getEmailMeta(): ?array
    {
        $email = $this->meta['email'] ?? null;

        if (! is_array($email)) {
            return null;
        }

        // Turn each attachment's private storage path into a signed, downloadable
        // URL. Skipped for the conversation-list preview (withoutAttachmentUrl) to
        // avoid signing URLs for rows the user never opens.
        if (! $this->withoutAttachmentUrl && ! empty($email['attachments']) && is_array($email['attachments'])) {
            // A Gallery file sent from a template has no copy of its own: it
            // links to the asset, whose URL does not expire (and is null once
            // somebody deletes the file from the gallery).
            $galleryIds = array_filter(array_map(
                fn ($attachment) => is_array($attachment) && empty($attachment['path']) ? ($attachment['gallery_asset_id'] ?? null) : null,
                $email['attachments'],
            ));
            $gallery = $galleryIds === [] ? collect() : \App\Models\GalleryAsset::query()
                ->whereIn('id', $galleryIds)
                ->where('tenant_id', $this->conversation?->connection?->tenant_id)
                ->get()
                ->keyBy('id');

            $email['attachments'] = array_map(function ($attachment) use ($gallery) {
                $path = $attachment['path'] ?? null;
                $attachment['url'] = $path
                    ? $this->resolveAttachmentUrl($path)
                    : (isset($attachment['gallery_asset_id']) ? $gallery->get((int) $attachment['gallery_asset_id'])?->publicUrl() : null);

                return $attachment;
            }, $email['attachments']);
        }

        // The HTML body itself stays on disk (too large for broadcasts and
        // IndexedDB); the SPA fetches it on demand when this flag is set.
        $email['has_html'] = ! empty($email['html_path']);
        unset($email['html_path']);

        return ['email' => $email];
    }

    /**
     * Get processed meta for WhatsApp Official (Cloud API) messages.
     * Surfaces the interactive structure so the UI can render buttons/lists
     * (outbound) and read which option the customer selected (inbound).
     */
    private function getWhatsappOfficialMeta(): ?array
    {
        return match ($this->message_type) {
            MessageType::Interactive => $this->getWhatsappOfficialInteractiveData(),
            // A template carrying buttons is recorded in the interactive shape
            // too (see TemplateBody), because that is what the customer saw.
            MessageType::Template => $this->getWhatsappOfficialInteractiveData(),
            MessageType::Contact => $this->getWhatsappOfficialContactData(),
            default => null,
        };
    }

    private function getWhatsappOfficialInteractiveData(): ?array
    {
        // Outbound: the sent payload is stored under meta.interactive.
        $outbound = $this->meta['interactive'] ?? null;
        // Inbound: the customer's reply lives in the raw webhook entry.
        $inbound = $this->meta['changes'][0]['value']['messages'][0] ?? [];
        $inboundReply = $inbound['interactive'] ?? null;

        // A template's quick-reply button arrives as `type: button`, not as
        // an interactive reply. Drawn in the interactive shape so the bubble
        // shows a tap, like a reply button does.
        if ($inboundReply === null && ($inbound['type'] ?? null) === 'button' && is_array($inbound['button'] ?? null)) {
            $inboundReply = [
                'type' => 'button_reply',
                'button_reply' => [
                    'id' => $inbound['button']['payload'] ?? null,
                    'title' => $inbound['button']['text'] ?? $inbound['button']['payload'] ?? null,
                ],
            ];
        }

        // A WhatsApp Flows screen sent back: the answers in response_json are
        // whatever the form asked, and the bubble only needs the label.
        if (($inboundReply['type'] ?? null) === 'nfm_reply') {
            $inboundReply = [
                'type' => 'nfm_reply',
                'nfm_reply' => array_intersect_key((array) ($inboundReply['nfm_reply'] ?? []), array_flip(['name', 'body'])),
            ];
        }

        $interactive = $outbound ?? $inboundReply;

        return $interactive ? ['interactive' => $interactive] : null;
    }

    /**
     * Shared contact cards (vCard), parsed into something a bubble can render.
     *
     * Read off the stored webhook rather than kept in a column of its own, so
     * a later fix to the parser applies to messages already in the table.
     */
    private function getWhatsappOfficialContactData(): ?array
    {
        $contacts = $this->meta['changes'][0]['value']['messages'][0]['contacts'] ?? null;

        if (! is_array($contacts)) {
            return null;
        }

        $cards = VCard::cardsFromCloudApi($contacts);

        return $cards === [] ? null : ['contacts' => $cards];
    }

    /**
     * Get processed meta for WhatsApp API Way messages
     */
    private function getWhatsappApiwayMeta(): ?array
    {
        return match ($this->message_type) {
            MessageType::Location => $this->getWhatsappApiwayLocationData(),
            MessageType::Contact => $this->getWhatsappApiwayContactData(),
            // Sent buttons are kept in the Cloud API's shape (see the send
            // handler), so the same bubble draws them.
            MessageType::Interactive => isset($this->meta['interactive']) ? ['interactive' => $this->meta['interactive']] : null,
            default => null,
        };
    }

    /**
     * Shared contact cards (vCard), parsed into something a bubble can render.
     *
     * The webhook is stored whole, so this is a read of what already arrived —
     * no second call to the channel, and re-parsing an old row picks up any
     * later fix to the parser.
     */
    private function getWhatsappApiwayContactData(): ?array
    {
        $cards = VCard::cardsFromWhatsmeow($this->apiwayMessageNode());

        return $cards === [] ? null : ['contacts' => $cards];
    }

    /**
     * The `Message` node of a stored API Way webhook.
     *
     * Two payload shapes are in the table: `Message` is what the whatsmeow
     * webhook has sent since the channel moved to the native format, and
     * `msgContent` is what rows written before that carry. Reading both keeps
     * history rendering instead of turning into empty bubbles.
     */
    private function apiwayMessageNode(): array
    {
        $node = $this->meta['Message'] ?? $this->meta['msgContent'] ?? null;

        return is_array($node) ? $node : [];
    }

    /**
     * Extract location data from WhatsApp API Way meta
     */
    private function getWhatsappApiwayLocationData(): ?array
    {
        $location = $this->apiwayMessageNode()['locationMessage'] ?? null;

        if (! $location) {
            return null;
        }

        $latitude = $location['degreesLatitude'] ?? null;
        $longitude = $location['degreesLongitude'] ?? null;

        if ($latitude === null || $longitude === null) {
            return null;
        }

        return [
            'location' => [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'google_maps_url' => "https://www.google.com/maps?q={$latitude},{$longitude}",
            ],
        ];
    }
}
