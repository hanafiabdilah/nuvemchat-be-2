<?php

namespace App\Services\Message\Handlers;

use App\Exceptions\ChannelCapabilityException;
use App\Exceptions\UnconfirmedSendException;
use App\Enums\Conversation\Type as ConversationType;
use App\Enums\Message\MessageType;
use App\Enums\Message\PresenceKind;
use App\Enums\Message\SenderType;
use App\Events\MessageReceived;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Media\MediaFilename;
use App\Services\Media\MediaStorage;
use App\Services\Message\Apiway\ApiwaySendHttp;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\ApiwaySendResponse;
use App\Services\Message\AudioNormalizer;
use App\Services\Flow\PixKeyNodes;
use App\Services\Message\Contracts\MarksMessagesAsRead;
use App\Services\Message\Contracts\PlacesCalls;
use App\Services\Message\Contracts\SendsPixKey;
use App\Services\Message\Contracts\SendsStickers;
use App\Services\Message\Contracts\SendsTypingIndicator;
use App\Services\Message\MessageHandlerInterface;
use App\Services\Message\OutboundMedia;
use App\Services\Message\StickerMedia;
use App\Services\Message\ViewOnce;
use App\Support\Errors\HasUserSafeMessage;
use App\Support\Errors\TransportFailure;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsappApiwayHandler implements MessageHandlerInterface, SendsTypingIndicator, MarksMessagesAsRead, SendsPixKey, PlacesCalls, SendsStickers
{
    /** Keys that may carry the node's message id in a send response (matched case-insensitively). */
    private const ID_KEYS = ['id', 'messageid', 'message_id', 'msgid'];

    /**
     * The field on every send-* that quotes an earlier message (the core fills
     * in the quoted author and excerpt itself). Not `messageId`: on send-* that
     * names the id the *new* message is given, so replies sent with it left the
     * panel unquoted — and could reuse the quoted message's id. Edit, delete,
     * react and read-message still take `messageId`, because there it is the
     * target message.
     */
    private const REPLY_FIELD = 'replyTo';

    /** Our key types in the core's spelling (send-pix `type`). */
    private const PIX_KEY_TYPES = [
        'cpf' => 'cpf',
        'cnpj' => 'cnpj',
        'phone' => 'telefone',
        'email' => 'email',
        'evp' => 'aleatoria',
    ];

    /** Envelope keys worth descending into; anything else is payload, not wrapper. */
    private const ID_WRAPPERS = ['data', 'key', 'result', 'response'];

    private function base(): string
    {
        return \App\Services\Connection\Proxy\ApiwayConfig::baseUrl();
    }

    /**
     * The send-payload field that makes a picture or a video "view once".
     *
     * MessageService only leaves `view_once` set where the channel supports
     * it, so this handler does not ask again. `viewOnce` is whatsmeow's own
     * name for the flag on an image or video message.
     *
     * @return array<string, bool>
     */
    private function viewOnceFields(array $data): array
    {
        return ViewOnce::requested($data) ? ['viewOnce' => true] : [];
    }

    /**
     * Files above this are not sent inside the request.
     *
     * The core takes 20 MB of body, and a file grows by a third as base64 plus
     * a little more when its slashes are escaped in JSON.
     */
    private const INLINE_MAX_BYTES = 14_000_000;

    /** @param  array<string, mixed>  $payload */
    private function post(Connection $connection, string $endpoint, array $payload, string $idempotencyKey): Response
    {
        return ApiwaySendHttp::request($connection->credentials['token'], $idempotencyKey)
            ->post($this->base() . "/v1/message/{$endpoint}?instanceId=" . $connection->credentials['instance_id'], $payload);
    }

    /** One per message, and the same on every attempt at it — see ApiwaySendHttp. */
    private function newIdempotencyKey(): string
    {
        return (string) Str::uuid();
    }

    /**
     * The file itself as the core takes it, or null when it is too big for the
     * request. Always with the `data:` prefix: bare base64 is refused.
     */
    private function dataUri(string $content, string $mimeType): ?string
    {
        return strlen($content) <= self::INLINE_MAX_BYTES
            ? "data:{$mimeType};base64," . base64_encode($content)
            : null;
    }

    /**
     * URL fast-path: the API Way send-{type} endpoints accept a URL directly in
     * the media field, so reference the caller's URL, store it as the attachment
     * and skip hosting/persisting bytes. Throws on a non-success response so the
     * caller can fall back to downloading the file.
     */
    private function sendMediaByUrl(
        Conversation $conversation,
        array $data,
        string $fieldKey,
        string $endpointType,
        MessageType $messageTypeEnum,
        string $url,
        string $idempotencyKey,
        array $extraPayload = [],
        array $extraMeta = [],
        ?string $body = null,
    ): Message {
        $connection = $conversation->connection;
        $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

        $payload = array_merge([
            'phone' => $conversation->external_id,
            $fieldKey => $url,
        ], $extraPayload);

        if ($repliedMessageExternalId) {
            $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
        }

        $response = $this->post($connection, 'send-' . $endpointType, $payload, $idempotencyKey);

        if (! ApiwaySendResponse::accepted($response)) {
            $reason = "API Way rejected {$endpointType} URL: " . $response->body();

            throw ApiwaySendResponse::mayHaveBeenDelivered($response)
                ? new UnconfirmedSendException($reason)
                : new Exception($reason);
        }

        $responseArray = $response->json();

        $message = $conversation->messages()->create([
            'external_id' => $this->getMessageId($responseArray) ?: uniqid('apiway_', true),
            'sender_type' => SenderType::Outgoing,
            'message_type' => $messageTypeEnum,
            'body' => $body,
            'replied_message_id' => $data['replied_message_id'] ?? null,
            'sent_at' => $this->getMessageSentAt($responseArray),
            'meta' => array_merge($responseArray, $extraMeta),
        ]);
        ApiwaySendQueue::track($message, $connection);

        $message->update(['attachment' => $url]);

        return $message;
    }

    /**
     * What to store for a send, as the message's meta — or the exception that
     * says it did not go.
     *
     * Every send here used to store whatever came back without asking, so a
     * refusal became a message with one tick and the flow walked on as if the
     * customer had it. Only an accepted send is stored as sent now. One nobody
     * can vouch for is stored as unconfirmed, and a refused one throws, as on
     * every other channel.
     *
     * A connection lost on our side is read here too: unless it never got
     * through, the core may be sending this very message.
     *
     * @param  callable(): Response  $send
     * @param  bool  $mayAlreadyBeSent  An earlier attempt at this same message
     *                                  may have gone out, so a refusal of this
     *                                  one does not mean the customer has nothing.
     * @return array<string, mixed>
     */
    private function sendResult(callable $send, Conversation $conversation, string $kind, bool $mayAlreadyBeSent = false): array
    {
        $context = [
            'kind' => $kind,
            'conversation_id' => $conversation->id,
            'connection_id' => $conversation->connection_id,
        ];

        try {
            $response = $send();
        } catch (HttpConnectionException $e) {
            if (! $mayAlreadyBeSent && TransportFailure::undelivered($e)) {
                throw $e;
            }

            return $this->unconfirmed([], $context + ['error' => $e->getMessage()]);
        }

        if (ApiwaySendResponse::accepted($response)) {
            return $response->json();
        }

        if (! $mayAlreadyBeSent && ! ApiwaySendResponse::mayHaveBeenDelivered($response)) {
            throw ApiwaySendResponse::refusal($response, $context);
        }

        $body = $response->json();

        return $this->unconfirmed(is_array($body) ? $body : [], $context + [
            'status' => $response->status(),
            'response' => mb_substr($response->body(), 0, 500),
        ]);
    }

    /**
     * @param  array<string, mixed>  $body  The core's answer, kept for diagnosis.
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function unconfirmed(array $body, array $context): array
    {
        Log::warning('WhatsappApiwayHandler: a send could not be confirmed, it may have been delivered', $context);

        return array_merge($body, [ApiwaySendQueue::META_KEY => ApiwaySendQueue::unconfirmedState()]);
    }

    /** Null for an unconfirmed send: there is no WhatsApp id for a receipt to match. */
    private function externalId(array $result): ?string
    {
        return ApiwaySendQueue::isUnconfirmed($result) ? null : $this->getMessageId($result);
    }

    /** Whether a failed first attempt may have reached the customer anyway. */
    private function mayAlreadyBeSent(\Throwable $th): bool
    {
        return $th instanceof UnconfirmedSendException
            || ($th instanceof HttpConnectionException && ! TransportFailure::undelivered($th));
    }

    /**
     * What a send leaves with when it fails: copy already written for a person
     * goes out as it is, anything else behind a generic sentence that
     * MessageService::guard() translates.
     */
    private function sendFailure(string $fallback, \Throwable $th): \Throwable
    {
        return $th instanceof HasUserSafeMessage ? $th : new Exception($fallback, 0, $th);
    }

    /**
     * The id the WhatsApp node assigned to a message we just sent.
     *
     * This is load-bearing far beyond bookkeeping: delivery/read receipts,
     * edit, delete and — the reason this got hardened — inbound *reactions*
     * all locate a message by `messages.external_id`. An outgoing row saved
     * without one can never be reacted to, ticked, edited or deleted, and the
     * only symptom is a "target not found" line in the log.
     *
     * The core wraps its response as `{ success, data }` and passes the node's
     * payload through verbatim, so the id keeps moving: it has been seen as a
     * bare string in `data`, at `data.id`, and — the shape the current build
     * returns — one envelope deeper and capitalised, at
     * `data.data.Id` (`{success, data:{code, success, data:{Details, Id, Timestamp}}}`).
     * Betting on a fixed path is what left every panel-sent message with an
     * empty `external_id`, so instead walk the envelope and match id-ish keys
     * case-insensitively, and shout when none match so the real field shows up
     * in the logs instead of a silent empty id.
     */
    public function getMessageId(array $payload): string
    {
        $id = $this->findMessageId($payload);

        if ($id !== null) {
            return $id;
        }

        Log::warning('WhatsappApiwayHandler: send response carried no message id — receipts, edits, deletes and reactions cannot match this message', [
            'response' => $payload,
        ]);

        return '';
    }

    /**
     * Depth-first hunt for the node id: id-ish keys at this level first, then
     * down the known envelope wrappers. `data` alone may also *be* the id.
     */
    private function findMessageId(array $payload, int $depth = 0): ?string
    {
        foreach ($payload as $key => $value) {
            if (! in_array(strtolower((string) $key), self::ID_KEYS, true)) {
                continue;
            }

            if (is_string($value) && $value !== '') {
                return $value;
            }

            if (is_int($value)) {
                return (string) $value;
            }
        }

        if ($depth >= 4) {
            return null;
        }

        foreach (self::ID_WRAPPERS as $wrapper) {
            $nested = $payload[$wrapper] ?? null;

            if ($wrapper === 'data' && is_string($nested) && $nested !== '') {
                return $nested;
            }

            if (is_array($nested) && ($found = $this->findMessageId($nested, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    public function getMessageSentAt(array $payload): Carbon
    {
        return Carbon::now(); // Assuming message is sent now
    }

    private function getRepliedMessageExternalId(Conversation $conversation, ?int $repliedMessageId): ?string
    {
        if (!$repliedMessageId) {
            return null;
        }

        $repliedMessage = Message::where('id', $repliedMessageId)
            ->where('conversation_id', $conversation->id)
            ->first();

        if (!$repliedMessage) {
            Log::warning('WhatsappApiwayHandler: Replied message not found', [
                'replied_message_id' => $repliedMessageId,
                'conversation_id' => $conversation->id,
            ]);
            return null;
        }

        return $repliedMessage->external_id;
    }

    public function handleSendMessage(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'message' => 'required|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();

        try {
            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

            $payload = [
                'phone' => $conversation->external_id,
                'message' => $data['message'],
            ];

            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-text', $payload, $idempotencyKey),
                $conversation,
                'text',
            );

            Log::info('WhatsappApiwayHandler: Text message sent', [
                'response' => $responseArray,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Text,
                'body' => $data['message'],
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => $responseArray,
            ]);
            ApiwaySendQueue::track($message, $connection);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send message', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp message', $th);
        }
    }

    /**
     * Reply buttons: POST /v1/message/send-buttons.
     *
     * Takes the same data the Cloud API handler takes for `button`, so the
     * flow node and the composer hand both channels one shape.
     * The core has a single text field, so a header becomes the first line.
     *
     * Unlike the other sends here, a refusal throws instead of being stored:
     * every caller has a plain-text version to fall back on, and it can only
     * do that if it is told.
     */
    public function handleSendInteractive(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'interactive_type' => 'required|in:button',
            'body' => 'required|string|max:1024',
            'header' => 'nullable|string|max:60',
            'footer' => 'nullable|string|max:60',
            'buttons' => 'required|array|min:1|max:3',
            'buttons.*.id' => 'nullable|string|max:256',
            'buttons.*.title' => 'required|string|max:20',
        ])->validate();

        $connection = $conversation->connection;

        $buttons = array_map(fn ($button, $i) => [
            'id' => (string) (($button['id'] ?? '') !== '' ? $button['id'] : 'btn_' . ($i + 1)),
            'title' => $button['title'],
        ], array_values($data['buttons']), array_keys(array_values($data['buttons'])));

        $header = trim((string) ($data['header'] ?? ''));
        $footer = trim((string) ($data['footer'] ?? ''));

        $payload = array_filter([
            'phone' => $conversation->external_id,
            'message' => $header !== '' ? $header . "\n\n" . $data['body'] : $data['body'],
            'footerText' => $footer !== '' ? $footer : null,
            'buttons' => array_map(fn ($button) => ['buttonId' => $button['id'], 'label' => $button['title']], $buttons),
        ], fn ($value) => $value !== null);

        try {
            $response = $this->post($connection, 'send-buttons', $payload, $this->newIdempotencyKey());

            $responseArray = $response->json() ?? [];

            if ($response->failed() || ($responseArray['success'] ?? true) === false) {
                Log::error('WhatsappApiwayHandler: core refused the buttons', [
                    'status' => $response->status(),
                    'response' => $responseArray ?: mb_substr($response->body(), 0, 500),
                    'conversation_id' => $conversation->id,
                    'connection_id' => $connection->id,
                ]);

                throw new Exception('send-buttons refused (HTTP ' . $response->status() . ')');
            }

            // Stored in the Cloud API's shape: it is what the bubble already
            // knows how to draw, and what the customer saw is the same thing.
            $interactive = array_filter([
                'type' => 'button',
                'header' => $header !== '' ? ['type' => 'text', 'text' => $header] : null,
                'body' => ['text' => $data['body']],
                'footer' => $footer !== '' ? ['text' => $footer] : null,
                'action' => ['buttons' => array_map(fn ($button) => ['type' => 'reply', 'reply' => $button], $buttons)],
            ], fn ($value) => $value !== null);

            $message = $conversation->messages()->create([
                'external_id' => $this->getMessageId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Interactive,
                'body' => $data['body'],
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => array_merge($responseArray, ['interactive' => $interactive]),
            ]);
            ApiwaySendQueue::track($message, $connection);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send buttons', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw new Exception('Failed to send WhatsApp buttons', 0, $th);
        }
    }

    /**
     * The Pix card: POST /v1/message/send-pix.
     *
     * The core takes four things — the number, the receiver's name, the key
     * and its type — and WhatsApp draws them as the card with the "Copiar
     * chave Pix" button. There is no field for an amount or a text, so the Pix
     * key node sends its message as a bubble of its own before this one.
     *
     * The key goes in the directory's spelling (PixKeyNodes::normalizeKey):
     * it is what the button copies, and a phone key without its "+55" is one a
     * bank app may not find. The type names are the core's documented ones.
     *
     * A refusal throws, like the buttons: the node has the text version to
     * fall back on.
     *
     * @param  array<string, mixed>  $pix  a PixKeyNodes::resolve() result
     */
    public function handleSendPixKey(Conversation $conversation, array $pix): ?Message
    {
        $connection = $conversation->connection;

        // The card has no amount, so neither does the record of it: the bubble
        // in the panel shows what the customer saw.
        $shown = array_merge($pix, ['amount_cents' => null]);

        $payload = [
            'phone' => $conversation->external_id,
            'merchantName' => PixKeyNodes::merchantName($pix),
            'pixKey' => $pix['key'],
            'type' => self::PIX_KEY_TYPES[$pix['key_type']] ?? $pix['key_type'],
        ];

        try {
            $response = $this->post($connection, 'send-pix', $payload, $this->newIdempotencyKey());

            $responseArray = $response->json() ?? [];

            if ($response->failed() || ($responseArray['success'] ?? true) === false) {
                Log::error('WhatsappApiwayHandler: core refused the Pix card', [
                    'status' => $response->status(),
                    'response' => $responseArray ?: mb_substr($response->body(), 0, 500),
                    'conversation_id' => $conversation->id,
                    'connection_id' => $connection->id,
                ]);

                throw new Exception('send-pix refused (HTTP ' . $response->status() . ')');
            }

            $message = $conversation->messages()->create([
                'external_id' => $this->getMessageId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Interactive,
                'body' => PixKeyNodes::summary($shown),
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => array_merge($responseArray, ['pix' => PixKeyNodes::storedMeta($shown)]),
            ]);
            ApiwaySendQueue::track($message, $connection);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send the Pix card', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw new Exception('Failed to send the WhatsApp Pix card', 0, $th);
        }
    }

    /**
     * The core's codes for "the call is fine, the recording is not". Answered
     * by placing the call again without it: the ring is the part the flow is
     * there for, and a funnel should not lose it to a format problem.
     */
    private const CALL_AUDIO_REFUSALS = ['call_audio_not_supported', 'audio_not_supported', 'invalid_audio', 'audio_unavailable'];

    /**
     * Ring the customer: POST /v1/call/make.
     *
     * The core accepts the call and returns at once — it rings for
     * `ringSeconds`, plays `audioUrl` if the customer answers, and hangs up —
     * so what comes back is the call's id (the same `CallID` its events carry)
     * and how long the call can last at most. How it ended arrives later as a
     * `CallResult` webhook event. The contract is written up in
     * `apiway-call-endpoint.md` at the root of the monorepo.
     *
     * @return array{call_id: string, max_seconds: int|null, audio: bool}
     */
    public function handlePlaceCall(Conversation $conversation, int $ringSeconds, ?string $audioUrl): array
    {
        $connection = $conversation->connection;

        $response = $this->requestCall($conversation, $ringSeconds, $audioUrl);
        $audio = $audioUrl !== null;

        if ($audio && $response->failed()
            && in_array(strtolower((string) $response->json('error')), self::CALL_AUDIO_REFUSALS, true)) {
            Log::warning('WhatsappApiwayHandler: core refused the call recording, calling without it', [
                'status' => $response->status(),
                'response' => $response->json() ?: mb_substr($response->body(), 0, 500),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $response = $this->requestCall($conversation, $ringSeconds, null);
            $audio = false;
        }

        $data = $response->json('data');
        $data = is_array($data) ? $data : [];
        $callId = $data['callId'] ?? $data['call_id'] ?? $data['id'] ?? data_get($data, 'call.id');

        if ($response->failed() || $response->json('success') === false || ! is_string($callId) || $callId === '') {
            Log::error('WhatsappApiwayHandler: core refused the call', [
                'status' => $response->status(),
                'response' => $response->json() ?: mb_substr($response->body(), 0, 500),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw new Exception('call/make refused (HTTP ' . $response->status() . ')');
        }

        $maxSeconds = $data['maxDurationSeconds'] ?? $data['max_duration_seconds'] ?? null;

        return [
            'call_id' => $callId,
            'max_seconds' => is_numeric($maxSeconds) ? (int) $maxSeconds : null,
            'audio' => $audio,
        ];
    }

    private function requestCall(Conversation $conversation, int $ringSeconds, ?string $audioUrl): \Illuminate\Http\Client\Response
    {
        $connection = $conversation->connection;

        return Http::withHeaders([
            'Authorization' => 'Bearer ' . $connection->credentials['token'],
        ])
            // The core answers once the call is accepted, not when it ends; a
            // recording it has to fetch first is the slow part.
            ->timeout(30)
            ->post($this->base() . '/v1/call/make?instanceId=' . $connection->credentials['instance_id'], array_filter([
                'phone' => $conversation->external_id,
                'ringSeconds' => $ringSeconds,
                'audioUrl' => $audioUrl,
            ], fn ($value) => $value !== null));
    }

    public function handleSendImage(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'image' => 'required_without:media_url|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'media_url' => 'required_without:image|url',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();

        $media = OutboundMedia::fromData($data, 'image');
        $mayAlreadyBeSent = false;
        if ($media && $media->isUrl()) {
            try {
                return $this->sendMediaByUrl(
                    $conversation,
                    $data,
                    'image',
                    'image',
                    MessageType::Image,
                    $media->url,
                    $idempotencyKey,
                    ['caption' => $data['message'] ?? null] + $this->viewOnceFields($data),
                    [],
                    $data['message'] ?? null,
                );
            } catch (\Throwable $th) {
                $mayAlreadyBeSent = $this->mayAlreadyBeSent($th);

                Log::warning('WhatsappApiwayHandler: URL image send failed, falling back to download', [
                    'error' => $th->getMessage(),
                    'conversation_id' => $conversation->id,
                ]);
                $file = $media->toUploadedFile();
                if (!$file) {
                    throw new Exception('Failed to send WhatsApp image by URL and download fallback failed', 0, $th);
                }
                $data['image'] = $file;
            }
        }

        try {
            // Get image content and encode to base64
            $imageContent = file_get_contents($data['image']->getRealPath());
            $imageBase64 = base64_encode($imageContent);

            // Get mime type and create data URI format
            $mimeType = $data['image']->getMimeType();
            $imageDataUri = 'data:' . $mimeType . ';base64,' . $imageBase64;

            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

            $payload = [
                'phone' => $conversation->external_id,
                'image' => $imageDataUri,
                'caption' => $data['message'] ?? null,
            ] + $this->viewOnceFields($data);

            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-image', $payload, $idempotencyKey),
                $conversation,
                'image',
                $mayAlreadyBeSent,
            );

            Log::info('WhatsappApiwayHandler: Image message sent', [
                'response' => $responseArray,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Image,
                'body' => $data['message'] ?? null,
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => $responseArray,
            ]);
            ApiwaySendQueue::track($message, $connection);

            // Store the original image content (not base64)
            $mediaPath = MediaFilename::path('media', (string) $message->id, $data['image']->getClientOriginalName(), $data['image']->getClientOriginalExtension());
            MediaStorage::disk()->put($mediaPath, $imageContent);

            $message->update([
                'attachment' => $mediaPath,
            ]);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send image message', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp image message', $th);
        }
    }

    /**
     * The core's `POST /v1/message/send-sticker` (`{phone, sticker}`), with the
     * sticker as a URL or a `data:image/webp;base64,…` URI — the same two
     * shapes every other send-* endpoint takes. StickerMedia leaves the URL in
     * place only when it already is a WhatsApp sticker, so the core is never
     * asked to fetch a PNG and call it one.
     */
    public function handleSendSticker(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'sticker' => 'required_without:media_url|file',
            'media_url' => 'required_without:sticker|url',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();
        $media = StickerMedia::prepare(OutboundMedia::fromData($data, 'sticker'));
        $mayAlreadyBeSent = false;

        if ($media->isUrl()) {
            try {
                return $this->sendMediaByUrl($conversation, $data, 'sticker', 'sticker', MessageType::Sticker, $media->url, $idempotencyKey);
            } catch (\Throwable $th) {
                $mayAlreadyBeSent = $this->mayAlreadyBeSent($th);

                Log::warning('WhatsappApiwayHandler: URL sticker send failed, falling back to download', [
                    'error' => $th->getMessage(),
                    'conversation_id' => $conversation->id,
                ]);

                $file = $media->toUploadedFile();
                if (! $file) {
                    throw new Exception('Failed to send WhatsApp sticker by URL and download fallback failed', 0, $th);
                }
                $media = OutboundMedia::fromFile($file);
            }
        }

        $file = $media->file;

        try {
            $content = file_get_contents($file->getRealPath());

            $payload = [
                'phone' => $conversation->external_id,
                'sticker' => 'data:image/webp;base64,'.base64_encode($content),
            ];

            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);
            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-sticker', $payload, $idempotencyKey),
                $conversation,
                'sticker',
                $mayAlreadyBeSent,
            );

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray) ?: uniqid('apiway_', true),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Sticker,
                'body' => null,
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => $responseArray,
            ]);
            ApiwaySendQueue::track($message, $connection);

            $mediaPath = MediaFilename::path('media', (string) $message->id, $file->getClientOriginalName(), 'webp');
            MediaStorage::disk()->put($mediaPath, $content);
            $message->update(['attachment' => $mediaPath]);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send sticker', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp sticker', $th);
        }
    }

    public function handleSendAudio(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            // mp4: an iPhone recording that sniffs as video/mp4 (see TelegramHandler).
            'audio' => 'required_without:media_url|file|mimes:ogg,mp3,wav,m4a,mp4,opus,webm|max:16384',
            'media_url' => 'required_without:audio|url',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();

        $media = OutboundMedia::fromData($data, 'audio');
        $mayAlreadyBeSent = false;
        if ($media && $media->isUrl()) {
            try {
                return $this->sendMediaByUrl(
                    $conversation,
                    $data,
                    'audio',
                    'audio',
                    MessageType::Audio,
                    $media->url,
                    $idempotencyKey,
                );
            } catch (\Throwable $th) {
                $mayAlreadyBeSent = $this->mayAlreadyBeSent($th);

                Log::warning('WhatsappApiwayHandler: URL audio send failed, falling back to download', [
                    'error' => $th->getMessage(),
                    'conversation_id' => $conversation->id,
                ]);
                $file = $media->toUploadedFile();
                if (!$file) {
                    throw new Exception('Failed to send WhatsApp audio by URL and download fallback failed', 0, $th);
                }
                $data['audio'] = $file;
            }
        }

        try {
            $inputPath = $data['audio']->getRealPath();
            $audioContent = file_get_contents($inputPath);
            $extension = strtolower($data['audio']->getClientOriginalExtension());

            /**
             * A chained Ogg is an accepted format that WhatsApp still refuses
             * to play: the AI's long replies come back as two logical streams
             * concatenated, and the recipient is told the audio is no longer
             * available. It is caught here for the same reason as on the Cloud
             * API side — the client on the other end is the same one.
             */
            $chainedOgg = $extension === 'ogg' && AudioNormalizer::isChainedOgg($inputPath);

            // Convert to OGG if not MP3 or OGG
            if (!in_array($extension, ['mp3', 'ogg']) || $chainedOgg) {
                Log::info('WhatsappApiwayHandler: Converting audio to OGG', [
                    'original_format' => $extension,
                    'chained_ogg' => $chainedOgg,
                ]);

                /**
                 * Converted by the shared normaliser rather than an ffmpeg
                 * line of our own. The inline version predated it and drifted:
                 * it kept the source's timeline, so a browser recording became
                 * an Ogg whose granules are not whole Opus frames — the defect
                 * that made WhatsApp refuse to play agent voice notes.
                 */
                $converted = app(AudioNormalizer::class)->toOggOpus($data['audio']);
                $outputPath = $converted->getRealPath();

                $audioContent = file_get_contents($outputPath);
                $extension = 'ogg';
                $mimeType = 'audio/ogg';

                // Clean up temp file
                @unlink($outputPath);
            } else {
                // Use original for MP3/OGG
                $mimeType = $extension === 'mp3' ? 'audio/mpeg' : 'audio/ogg';
            }

            // Encode to base64 with data URI
            $audioBase64 = base64_encode($audioContent);
            $audioDataUri = 'data:' . $mimeType . ';base64,' . $audioBase64;

            Log::info('WhatsappApiwayHandler: Sending audio', [
                'format' => $extension,
                'mime_type' => $mimeType,
                'size' => strlen($audioContent),
            ]);

            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

            $payload = [
                'phone' => $conversation->external_id,
                'audio' => $audioDataUri,
            ];

            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-audio', $payload, $idempotencyKey),
                $conversation,
                'audio',
                $mayAlreadyBeSent,
            );

            Log::info('WhatsappApiwayHandler: Audio message sent', [
                'response' => $responseArray,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Audio,
                'body' => null,
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => $responseArray,
            ]);
            ApiwaySendQueue::track($message, $connection);

            // Store the converted audio content
            $mediaPath = MediaFilename::path('media', (string) $message->id, $data['audio']->getClientOriginalName(), $extension);
            MediaStorage::disk()->put($mediaPath, $audioContent);

            $message->update([
                'attachment' => $mediaPath,
            ]);

            return $message;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to send audio message', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp audio message', $th);
        }
    }

    public function handleSendVideo(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'video' => 'required_without:media_url|file|mimes:mp4,avi,mov,wmv,flv,webm,mkv|max:'.\App\Enums\Connection\Channel::WhatsappApiway->videoMaxKilobytes(),
            'media_url' => 'required_without:video|url',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();
        $tempPublicPath = null;

        $media = OutboundMedia::fromData($data, 'video');
        $mayAlreadyBeSent = false;
        if ($media && $media->isUrl()) {
            try {
                return $this->sendMediaByUrl(
                    $conversation,
                    $data,
                    'video',
                    'video',
                    MessageType::Video,
                    $media->url,
                    $idempotencyKey,
                    ['caption' => $data['message'] ?? null] + $this->viewOnceFields($data),
                    [],
                    $data['message'] ?? null,
                );
            } catch (\Throwable $th) {
                $mayAlreadyBeSent = $this->mayAlreadyBeSent($th);

                Log::warning('WhatsappApiwayHandler: URL video send failed, falling back to download', [
                    'error' => $th->getMessage(),
                    'conversation_id' => $conversation->id,
                ]);
                $file = $media->toUploadedFile();
                if (!$file) {
                    throw new Exception('Failed to send WhatsApp video by URL and download fallback failed', 0, $th);
                }
                $data['video'] = $file;
            }
        }

        try {
            $videoContent = file_get_contents($data['video']->getRealPath());
            $mimeType = (string) $data['video']->getMimeType();

            // Inside the request whenever it fits — see handleSendDocument().
            $video = $this->dataUri($videoContent, str_starts_with($mimeType, 'video/') ? $mimeType : 'video/mp4');

            if ($video === null) {
                $tempPublicPath = MediaFilename::path('videos', MediaFilename::token(), $data['video']->getClientOriginalName(), $data['video']->getClientOriginalExtension());
                MediaStorage::outbound()->put($tempPublicPath, $videoContent);
                $video = MediaStorage::outboundUrl($tempPublicPath);
            }

            Log::info('WhatsappApiwayHandler: Sending video', [
                'inline' => $tempPublicPath === null,
                'size' => strlen($videoContent),
                'conversation_id' => $conversation->id,
            ]);

            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

            $payload = [
                'phone' => $conversation->external_id,
                'video' => $video,
                'caption' => $data['message'] ?? null,
            ] + $this->viewOnceFields($data);

            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-video', $payload, $idempotencyKey),
                $conversation,
                'video',
                $mayAlreadyBeSent,
            );

            Log::info('WhatsappApiwayHandler: Video message sent', [
                'response' => $responseArray,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Video,
                'body' => $data['message'] ?? null,
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => $responseArray,
            ]);
            ApiwaySendQueue::track($message, $connection);

            // Store the original video content permanently
            $mediaPath = MediaFilename::path('media', (string) $message->id, $data['video']->getClientOriginalName(), $data['video']->getClientOriginalExtension());
            MediaStorage::disk()->put($mediaPath, $videoContent);

            $message->update([
                'attachment' => $mediaPath,
            ]);

            // Delete temporary public file
            // MediaStorage::outbound()->delete($tempPublicPath);

            return $message;
        } catch (\Throwable $th) {
            // Clean up temporary file if exists
            if ($tempPublicPath && MediaStorage::outbound()->exists($tempPublicPath)) {
                MediaStorage::outbound()->delete($tempPublicPath);
            }

            Log::error('WhatsappApiwayHandler: Failed to send video message', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp video message', $th);
        }
    }

    public function handleSendDocument(Conversation $conversation, array $data): ?Message
    {
        validator($data, [
            'document' => 'required_without:media_url|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar,csv|max:102400',
            'media_url' => 'required_without:document|url',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        $connection = $conversation->connection;
        $idempotencyKey = $this->newIdempotencyKey();
        $tempPublicPath = null;

        $media = OutboundMedia::fromData($data, 'document');
        $mayAlreadyBeSent = false;
        if ($media && $media->isUrl()) {
            try {
                return $this->sendMediaByUrl(
                    $conversation,
                    $data,
                    'document',
                    'document',
                    MessageType::Document,
                    $media->url,
                    $idempotencyKey,
                    [
                        'fileName' => $media->filename,
                        'extension' => $media->extension,
                        'caption' => $data['message'] ?? null,
                    ],
                    ['filename' => $media->filename],
                    $data['message'] ?? null,
                );
            } catch (\Throwable $th) {
                $mayAlreadyBeSent = $this->mayAlreadyBeSent($th);

                Log::warning('WhatsappApiwayHandler: URL document send failed, falling back to download', [
                    'error' => $th->getMessage(),
                    'conversation_id' => $conversation->id,
                ]);
                $file = $media->toUploadedFile();
                if (!$file) {
                    throw new Exception('Failed to send WhatsApp document by URL and download fallback failed', 0, $th);
                }
                $data['document'] = $file;
            }
        }

        try {
            $documentContent = file_get_contents($data['document']->getRealPath());

            // Get original filename and extension
            $filename = $data['document']->getClientOriginalName();
            $extension = $data['document']->getClientOriginalExtension();

            // Inside the request whenever it fits, like every other file here:
            // the core then has nothing to download, which is where a URL
            // fails. By its extension first — an Office file is a zip to the
            // sniffer.
            $document = $this->dataUri(
                $documentContent,
                OutboundMedia::mimeFromExtension($extension) ?? $data['document']->getMimeType() ?? 'application/octet-stream',
            );

            if ($document === null) {
                $tempPublicPath = MediaFilename::path('documents', MediaFilename::token(), $filename, $extension);
                MediaStorage::outbound()->put($tempPublicPath, $documentContent);
                $document = MediaStorage::outboundUrl($tempPublicPath);
            }

            Log::info('WhatsappApiwayHandler: Sending document', [
                'inline' => $tempPublicPath === null,
                'filename' => $filename,
                'extension' => $extension,
                'size' => strlen($documentContent),
                'conversation_id' => $conversation->id,
            ]);

            $repliedMessageExternalId = $this->getRepliedMessageExternalId($conversation, $data['replied_message_id'] ?? null);

            $payload = [
                'phone' => $conversation->external_id,
                'document' => $document,
                'fileName' => $filename,
                'extension' => $extension,
                'caption' => $data['message'] ?? null,
            ];

            if ($repliedMessageExternalId) {
                $payload[self::REPLY_FIELD] = $repliedMessageExternalId;
            }

            $responseArray = $this->sendResult(
                fn () => $this->post($connection, 'send-document', $payload, $idempotencyKey),
                $conversation,
                'document',
                $mayAlreadyBeSent,
            );

            Log::info('WhatsappApiwayHandler: Document message sent', [
                'response' => $responseArray,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message = $conversation->messages()->create([
                'external_id' => $this->externalId($responseArray),
                'sender_type' => SenderType::Outgoing,
                'message_type' => MessageType::Document,
                'body' => $data['message'] ?? null,
                'replied_message_id' => $data['replied_message_id'] ?? null,
                'sent_at' => $this->getMessageSentAt($responseArray),
                'meta' => array_merge($responseArray, ['filename' => $filename]),
            ]);
            ApiwaySendQueue::track($message, $connection);

            // Store the original document content permanently
            $mediaPath = MediaFilename::path('media', (string) $message->id, $filename, $extension);
            MediaStorage::disk()->put($mediaPath, $documentContent);

            $message->update([
                'attachment' => $mediaPath,
            ]);

            // Delete temporary public file
            // MediaStorage::outbound()->delete($tempPublicPath);

            return $message;
        } catch (\Throwable $th) {
            // Clean up temporary file if exists
            if ($tempPublicPath && MediaStorage::outbound()->exists($tempPublicPath)) {
                MediaStorage::outbound()->delete($tempPublicPath);
            }

            Log::error('WhatsappApiwayHandler: Failed to send document message', [
                'error' => $th->getMessage(),
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw $this->sendFailure('Failed to send WhatsApp document message', $th);
        }
    }

    public function handleEditMessage(Message $message, array $data): ?Message
    {
        // WhatsApp hanya support edit text message
        if ($message->message_type !== MessageType::Text) {
            throw new ChannelCapabilityException('No WhatsApp, apenas mensagens de texto podem ser editadas.');
        }

        validator($data, [
            'message' => 'required|string',
        ])->validate();

        $conversation = $message->conversation;
        $connection = $conversation->connection;

        try {
            // W-API endpoint untuk edit message
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $connection->credentials['token'],
            ])->post($this->base() . '/v1/message/edit-message?instanceId=' . $connection->credentials['instance_id'], [
                'phone' => $conversation->external_id,
                'messageId' => $message->external_id,
                'text' => $data['message'],
            ]);

            $responseArray = $response->json();

            // Cek jika API tidak support edit message
            if (!$response->successful()) {
                Log::warning('WhatsappApiwayHandler: Edit message may not be supported', [
                    'response' => $responseArray,
                    'status' => $response->status(),
                    'message_id' => $message->id,
                ]);

                throw new Exception('WhatsApp W-API does not support message editing or request failed: ' .
                    ($responseArray['message'] ?? 'Unknown error'));
            }

            Log::info('WhatsappApiwayHandler: Message edited successfully', [
                'response' => $responseArray,
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            // Update message di database
            $message->update([
                'body' => $data['message'],
                'edited_at' => Carbon::now(),
            ]);

            return $message->fresh();
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to edit message', [
                'error' => $th->getMessage(),
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw new Exception('Failed to edit WhatsApp message: ' . $th->getMessage(), 0, $th);
        }
    }

    public function handleDeleteMessage(Message $message): bool
    {
        $conversation = $message->conversation;
        $connection = $conversation->connection;

        try {
            // W-API menggunakan query parameters, bukan body
            $url = $this->base() . '/v1/message/delete-message?' . http_build_query([
                'instanceId' => $connection->credentials['instance_id'],
                'phone' => $conversation->external_id,
                'messageId' => $message->external_id,
            ]);

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $connection->credentials['token'],
            ])->delete($url);

            $responseArray = $response->json();

            Log::info('WhatsappApiwayHandler: Delete response received', [
                'status' => $response->status(),
                'response' => $responseArray,
            ]);

            if (!$response->successful()) {
                Log::warning('WhatsappApiwayHandler: Delete message request failed', [
                    'response' => $responseArray,
                    'status' => $response->status(),
                    'message_id' => $message->id,
                ]);

                throw new Exception('WhatsApp W-API delete message failed: ' .
                    ($responseArray['message'] ?? 'Unknown error'));
            }

            Log::info('WhatsappApiwayHandler: Message deleted successfully', [
                'response' => $responseArray,
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            $message->update([
                'unsend_at' => Carbon::now(),
            ]);

            return true;
        } catch (\Throwable $th) {
            Log::error('WhatsappApiwayHandler: Failed to delete message', [
                'error' => $th->getMessage(),
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
            ]);

            throw new Exception('Failed to delete WhatsApp message: ' . $th->getMessage(), 0, $th);
        }
    }

    /**
     * The one channel here whose indicator has no timeout: whatsmeow holds
     * `composing` until something replaces it, so the withdrawal is not a
     * nicety — without a `paused` the customer is left watching a phantom agent
     * type forever. Media is always `text`; "recording audio" would be a
     * different, and false, claim about what the agent is doing.
     */
    public function handleTyping(
        Conversation $conversation,
        bool $typing = true,
        PresenceKind $kind = PresenceKind::Typing,
    ): bool {
        $connection = $conversation->connection;
        $instanceId = $connection->credentials['instance_id'] ?? null;
        $token = $connection->credentials['token'] ?? null;

        if (!$instanceId || !$token) {
            return false;
        }

        $response = Http::withHeaders(['Authorization' => 'Bearer ' . $token])
            ->connectTimeout(5)
            ->timeout(10)
            ->post($this->base() . '/v1/chats/send-presence?instanceId=' . $instanceId, [
                'phone' => $conversation->external_id,
                'presence' => $typing ? 'composing' : 'paused',
                // whatsmeow carries the kind as an attribute on the composing
                // state rather than as a state of its own: `audio` is what
                // makes WhatsApp write "gravando áudio…" instead of
                // "digitando…". Unverified against this core's own docs — the
                // field was already being sent as `text`, and the whole call is
                // best-effort, so the worst case is a decoration the core
                // ignores.
                'media' => $kind->whatsmeowMedia(),
            ]);

        return $response->successful();
    }

    /**
     * Blue ticks on the customer's phone: POST /v1/message/read-message,
     * "Marcar mensagem como lida" (apiway.com.br/docs — the OpenAPI spec behind
     * that page is the route list for this core, and the only place these paths
     * are written down; note the group is *message*, not the *chats* group that
     * owns send-presence). Requires `phone` + `messageId`.
     *
     * whatsmeow marks read per message id within a chat and WhatsApp treats the
     * newest as a watermark, so one call for the last message settles the whole
     * thread — which is why the list of what was read is only read for its tail.
     *
     * `senderPhone` is the group case: in a group the chat is the `@g.us` JID
     * and the receipt still has to say whose message was read, which is the
     * per-message sender we already store on `messages.contact_id`. Sending it
     * for a private chat would be redundant at best, so it goes only where the
     * conversation is actually a group.
     */
    public function handleMarkAsRead(Conversation $conversation, Collection $messages): bool
    {
        $connection = $conversation->connection;
        $instanceId = $connection->credentials['instance_id'] ?? null;
        $token = $connection->credentials['token'] ?? null;

        if (!$instanceId || !$token) {
            return false;
        }

        $target = $messages->last(fn (Message $message) => filled($message->external_id))
            ?: $conversation->messages()
                ->where('sender_type', SenderType::Incoming)
                ->whereNotNull('external_id')
                ->latest('id')
                ->first();

        if (!$target) {
            return false;
        }

        $payload = [
            'phone' => $conversation->external_id,
            'messageId' => $target->external_id,
        ];

        if ($conversation->type === ConversationType::Group && $target->contact?->external_id) {
            $payload['senderPhone'] = $target->contact->external_id;
        }

        $response = Http::withHeaders(['Authorization' => 'Bearer ' . $token])
            ->connectTimeout(5)
            ->timeout(10)
            ->post($this->base() . '/v1/message/read-message?instanceId=' . $instanceId, $payload);

        if (! $response->successful()) {
            Log::warning('WhatsappApiwayHandler: core refused the read receipt', [
                'conversation_id' => $conversation->id,
                'connection_id' => $connection->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        }

        return true;
    }
}
