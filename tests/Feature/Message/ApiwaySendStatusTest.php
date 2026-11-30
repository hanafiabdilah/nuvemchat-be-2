<?php

use App\Enums\Broadcast\RecipientStatus;
use App\Enums\Broadcast\Source;
use App\Enums\Broadcast\Status as BroadcastStatus;
use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Flow\FlowStateStatus;
use App\Enums\Flow\NodeType;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Exceptions\UpstreamServiceException;
use App\Http\Resources\MessageResource;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowEdge;
use App\Models\FlowState;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Broadcast\BroadcastSender;
use App\Services\Flow\FlowExecutor;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PublicApiFixtures;

uses(RefreshDatabase::class);

/**
 * An API Way send the core did not accept must never be stored as sent.
 *
 * Found on 27 Nov 2026: a node timed out on every PDF for hours, and each one
 * was stored with a single tick and an empty id. The flow walked on, and the
 * business heard about it from its customers.
 *
 * The bodies below are the core's own, copied from production rows.
 */
const SEND_STATUS_MEDIA = 'https://cdn.example.com/Figurinhas.pdf';

beforeEach(function () {
    Event::fake();

    foreach (['local', 'public'] as $disk) {
        Storage::fake($disk);
    }
});

function sendStatusTimeout(string $path): array
{
    return [
        'error' => 'node_error',
        'message' => "node unreachable: Post \"http://185.14.238.35:8080{$path}\": context deadline exceeded",
    ];
}

function sendStatusRejected(): array
{
    return ['error' => 'whatsapp_rejected', 'message' => 'O WhatsApp recusou o envio (código 403).'];
}

function sendStatusAccepted(): array
{
    return ['success' => true, 'data' => ['code' => 200, 'data' => ['Details' => 'Sent', 'Id' => '3EB0OK'], 'success' => true]];
}

function sendStatusConversation(?User $user = null, ConversationStatus $status = ConversationStatus::Active): Conversation
{
    $user ??= User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    $connection = Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => Channel::WhatsappApiway,
        'name' => 'WhatsApp',
        'status' => ConnectionStatus::Active,
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);

    return Conversation::create([
        'contact_id' => Contact::create([
            'tenant_id' => $tenant->id,
            'external_id' => '5511932951604',
            'name' => 'Cliente',
        ])->id,
        'connection_id' => $connection->id,
        'external_id' => '5511932951604',
        'status' => $status,
        'user_id' => $status === ConversationStatus::Active ? $user->id : null,
    ]);
}

/** Each entry answers one core call, in order; the file itself always downloads. */
function fakeSendStatusCore(array ...$answers): object
{
    $calls = new class
    {
        public array $payloads = [];
    };

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function ($request) use ($calls, $answers) {
            $calls->payloads[] = $request->data();
            [$body, $status] = $answers[min(count($calls->payloads), count($answers)) - 1];

            return Http::response($body, $status);
        },
    ]);

    return $calls;
}

function sendStatusOutgoing(Conversation $conversation)
{
    return Message::where('conversation_id', $conversation->id)
        ->where('sender_type', SenderType::Outgoing)
        ->where('message_type', '!=', MessageType::Info);
}

// ── Refused ─────────────────────────────────────────────────────────────────

test('a refused text is an error in our words, and leaves no message behind', function (array $body, int $status, string $code) {
    fakeSendStatusCore([$body, $status]);
    $conversation = sendStatusConversation();

    try {
        (new MessageService)->sendMessage($conversation, ['message' => 'Oi']);
        $this->fail('The refusal was swallowed.');
    } catch (UpstreamServiceException $e) {
        expect($e->getErrorCode())->toBe($code)
            ->and($e->getMessage())->not->toContain('185.14')->not->toContain('node_error');
    }

    expect(sendStatusOutgoing($conversation)->count())->toBe(0);
})->with([
    'WhatsApp said no' => [fn () => sendStatusRejected(), 502, 'whatsapp_rejected'],
    'not a WhatsApp number' => [['error' => 'not_found', 'message' => 'number not on whatsapp'], 404, 'number_not_on_whatsapp'],
    // Timed out looking the number up, which happens before anything is sent.
    'timeout before sending' => [fn () => sendStatusTimeout('/user/check'), 502, 'apiway_instance_offline'],
    'core could not reach the node' => [['error' => 'node_error', 'message' => 'node unreachable: Post "http://10.0.0.1:8080/chat/send/text": dial tcp 10.0.0.1:8080: i/o timeout'], 502, 'apiway_instance_offline'],
    // The upload comes before the message, so not even a timeout there is open.
    'upload to WhatsApp failed' => [['error' => 'node_error', 'message' => 'failed to upload file: failed to execute request: Post "https://media-gru1-1.cdn.whatsapp.net/mms/document/x": context deadline exceeded'], 502, 'apiway_instance_offline'],
    'number lookup lost its connection' => [['error' => 'node_error', 'message' => 'failed to check if users are on WhatsApp: failed to send usync query: websocket disconnected before info query returned response'], 502, 'apiway_instance_offline'],
    'node without a session' => [['error' => 'node_error', 'message' => 'no session'], 502, 'apiway_instance_offline'],
    'number disconnected' => [['error' => 'instance_not_connected', 'message' => 'A instância está desconectada do WhatsApp. Leia o QR code ou use o código de pareamento para reconectar o número.'], 409, 'apiway_instance_unpaired'],
    'a 200 that says it failed' => [['success' => false, 'error' => 'whatsapp_rejected'], 200, 'whatsapp_rejected'],
]);

test('every kind of media reports a refusal', function (string $method, string $url) {
    fakeSendStatusCore([sendStatusRejected(), 502]);
    $conversation = sendStatusConversation();

    expect(fn () => (new MessageService)->{$method}($conversation, ['media_url' => $url]))
        ->toThrow(UpstreamServiceException::class, 'O WhatsApp recusou esta mensagem');

    expect(sendStatusOutgoing($conversation)->count())->toBe(0);
})->with([
    ['sendImage', 'https://cdn.example.com/a.png'],
    ['sendAudio', 'https://cdn.example.com/a.mp3'],
    ['sendVideo', 'https://cdn.example.com/a.mp4'],
    ['sendDocument', SEND_STATUS_MEDIA],
]);

test('the agent gets the reason instead of a message with a tick', function () {
    fakeSendStatusCore([sendStatusRejected(), 502]);
    $user = User::factory()->create();
    $conversation = sendStatusConversation($user);
    $user->connections()->attach($conversation->connection_id);

    $this->actingAs($user)
        ->postJson("/api/conversations/{$conversation->id}/send-message", ['message' => 'Oi'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'whatsapp_rejected');

    expect(sendStatusOutgoing($conversation)->count())->toBe(0);
});

// ── Nobody knows ────────────────────────────────────────────────────────────

test('a PDF that times out is stored as unconfirmed, not as sent', function () {
    $core = fakeSendStatusCore([sendStatusTimeout('/chat/send/document'), 502]);

    $message = (new MessageService)->sendDocument(sendStatusConversation(), ['media_url' => SEND_STATUS_MEDIA, 'message' => 'Parte 1'])->fresh();

    expect($core->payloads)->toHaveCount(2)
        ->and($message->external_id)->toBeNull()
        ->and($message->error)->toBeNull()
        ->and($message->attachment)->toEndWith('Figurinhas.pdf')
        ->and($message->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('unconfirmed');

    $sent = (new MessageResource($message))->resolve();

    expect($sent['meta']['send_queue']['status'])->toBe('unconfirmed')
        // The core's node address is stored for diagnosis and goes no further.
        ->and(json_encode($sent))->not->toContain('185.14');
});

test('every kind of media stores a timeout as unconfirmed', function (string $method, string $url, string $path) {
    fakeSendStatusCore([sendStatusTimeout($path), 502]);

    $message = (new MessageService)->{$method}(sendStatusConversation(), ['media_url' => $url]);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue()
        ->and($message->external_id)->toBeNull();
})->with([
    ['sendImage', 'https://cdn.example.com/a.png', '/chat/send/image'],
    ['sendAudio', 'https://cdn.example.com/a.mp3', '/chat/send/audio'],
    ['sendVideo', 'https://cdn.example.com/a.mp4', '/chat/send/video'],
]);

test('a page that is not the core\'s answer says nothing about the send, unless it turned it away', function () {
    Http::fake(['*/v1/message/send-text*' => Http::sequence()
        ->push('<html>502 Bad Gateway</html>', 502)
        ->push('<html>413 Request Entity Too Large</html>', 413)]);
    $conversation = sendStatusConversation();

    $message = (new MessageService)->sendMessage($conversation, ['message' => 'Oi']);
    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue();

    expect(fn () => (new MessageService)->sendMessage($conversation, ['message' => 'Oi']))
        ->toThrow(UpstreamServiceException::class);
});

// ── Two attempts ────────────────────────────────────────────────────────────

test('a second attempt that works is simply sent', function () {
    $core = fakeSendStatusCore([sendStatusTimeout('/chat/send/image'), 502], [sendStatusAccepted(), 200]);

    $message = (new MessageService)->sendImage(sendStatusConversation(), ['media_url' => 'https://cdn.example.com/a.png']);

    expect($core->payloads[1]['image'])->toStartWith('data:')
        ->and($message->external_id)->toBe('3EB0OK')
        ->and($message->meta)->not->toHaveKey(ApiwaySendQueue::META_KEY);
});

test('a refusal after a timeout does not prove the customer got nothing', function () {
    fakeSendStatusCore([sendStatusTimeout('/chat/send/image'), 502], [sendStatusRejected(), 502]);

    $message = (new MessageService)->sendImage(sendStatusConversation(), ['media_url' => 'https://cdn.example.com/a.png']);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue();
});

test('the same holds when it was our side that stopped waiting', function () {
    $calls = 0;

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function () use (&$calls) {
            return ++$calls === 1
                ? throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')
                : Http::response(sendStatusRejected(), 502);
        },
    ]);

    $message = (new MessageService)->sendDocument(sendStatusConversation(), ['media_url' => SEND_STATUS_MEDIA]);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue();
});

test('a message the core queued is still a queued message', function () {
    Http::fake(['*/v1/message/send-text*' => Http::response(['messageId' => 'cbb0de34', 'status' => 'queued'], 202)]);

    $message = (new MessageService)->sendMessage(sendStatusConversation(), ['message' => 'Oi']);

    expect($message->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('queued')
        ->and($message->external_id)->toBe('cbb0de34');
});

// ── Flows ───────────────────────────────────────────────────────────────────

function runSendStatusFlow(Conversation $conversation, array $items): FlowState
{
    $flow = Flow::create(['tenant_id' => $conversation->connection->tenant_id, 'name' => 'Entrega']);
    $start = $flow->nodes()->create(['type' => NodeType::Start, 'data' => null, 'position_x' => 0, 'position_y' => 0]);
    $node = $flow->nodes()->create(['type' => NodeType::Message, 'data' => ['messages' => $items], 'position_x' => 1, 'position_y' => 0]);
    $after = $flow->nodes()->create([
        'type' => NodeType::Message,
        'data' => ['messages' => [['message_type' => 'text', 'body' => 'Gostou do PDF?']]],
        'position_x' => 2,
        'position_y' => 0,
    ]);

    FlowEdge::create(['source_node_id' => $start->id, 'target_node_id' => $node->id]);
    FlowEdge::create(['source_node_id' => $node->id, 'target_node_id' => $after->id]);

    $conversation->getRelationValue('connection')->update(['flow_id' => $flow->id]);

    (new FlowExecutor)->startFlow($conversation->fresh());

    return FlowState::where('conversation_id', $conversation->id)->firstOrFail();
}

function sendStatusNote(Conversation $conversation): array
{
    return Message::where('conversation_id', $conversation->id)
        ->where('message_type', MessageType::Info)
        ->get()
        ->map(fn (Message $m) => $m->meta['info'] ?? [])
        ->first(fn (array $info) => str_starts_with((string) ($info['code'] ?? ''), 'flow_message_')) ?? [];
}

test('a flow stops at a PDF nobody confirmed, without sending it again or claiming it failed', function () {
    Queue::fake();
    $core = fakeSendStatusCore([sendStatusTimeout('/chat/send/document'), 502]);
    $conversation = sendStatusConversation(status: ConversationStatus::Pending);

    $state = runSendStatusFlow($conversation, [
        ['message_type' => 'document', 'body' => 'Parte 1', 'attachment_url' => SEND_STATUS_MEDIA],
    ]);

    expect($state->status)->toBe(FlowStateStatus::Failed)
        ->and(sendStatusNote($conversation))->toMatchArray(['code' => 'flow_message_unconfirmed'])
        ->and(sendStatusNote($conversation)['params']['position'])->toBe(1)
        // The PDF is in the thread; the question about it was never asked.
        ->and(sendStatusOutgoing($conversation)->pluck('body')->all())->toBe(['Parte 1'])
        // The URL and the download fallback, and nothing after them.
        ->and($core->payloads)->toHaveCount(2);

    Queue::assertNotPushed(App\Jobs\RunFlowMessageNode::class);
});

test('a flow stops at a refused message and says why', function () {
    fakeSendStatusCore([sendStatusRejected(), 502]);
    $conversation = sendStatusConversation(status: ConversationStatus::Pending);

    $state = runSendStatusFlow($conversation, [['message_type' => 'text', 'body' => 'Oi']]);

    expect($state->status)->toBe(FlowStateStatus::Failed)
        ->and(sendStatusNote($conversation)['code'])->toBe('flow_message_failed_reason')
        ->and(sendStatusNote($conversation)['params']['reason'])->toContain('O WhatsApp recusou esta mensagem')
        ->and(sendStatusOutgoing($conversation)->count())->toBe(0);
});

// ── Campaigns and the public API ────────────────────────────────────────────

function sendStatusRecipient(Conversation $conversation, array $payload, string $type): BroadcastRecipient
{
    $broadcast = Broadcast::create([
        'tenant_id' => $conversation->getRelationValue('connection')->tenant_id,
        'connection_id' => $conversation->connection_id,
        'created_by' => $conversation->user_id,
        'name' => 'Aviso',
        'status' => BroadcastStatus::Running,
        'source' => Source::Inbox,
        'resolve_after' => true,
        'content_type' => $type,
        'payload' => $payload,
        'rate_per_minute' => 60,
        'total_recipients' => 1,
    ]);

    return BroadcastRecipient::create([
        'broadcast_id' => $broadcast->id,
        'contact_id' => $conversation->contact_id,
        'conversation_id' => $conversation->id,
        'address' => 'thread-'.$conversation->id,
        'status' => RecipientStatus::Pending,
    ]);
}

test('an unconfirmed campaign message is not offered for a retry, and its thread stays open', function () {
    Http::fake(['*/v1/message/send-text*' => Http::response(sendStatusTimeout('/chat/send/text'), 502)]);
    $user = User::factory()->create();
    $conversation = sendStatusConversation($user);
    $user->connections()->attach($conversation->connection_id);

    $recipient = sendStatusRecipient($conversation, ['body' => 'Aviso'], 'text');
    app(BroadcastSender::class)->send($recipient->broadcast, $recipient);

    expect($recipient->fresh()->status)->toBe(RecipientStatus::Sent)
        ->and($recipient->fresh()->error)->toContain('did not confirm')
        ->and($conversation->fresh()->status)->toBe(ConversationStatus::Active);
});

test('a refused campaign message is a failed one', function () {
    Http::fake(['*/v1/message/send-text*' => Http::response(sendStatusRejected(), 502)]);
    $user = User::factory()->create();
    $conversation = sendStatusConversation($user);
    $user->connections()->attach($conversation->connection_id);

    $recipient = sendStatusRecipient($conversation, ['body' => 'Aviso'], 'text');
    app(BroadcastSender::class)->send($recipient->broadcast, $recipient);

    expect($recipient->fresh()->status)->toBe(RecipientStatus::Failed)
        ->and($recipient->fresh()->error)->toContain('O WhatsApp recusou esta mensagem');
});

test('the public API does not record a send the core says failed, even on a 200', function () {
    config(['services.billing.enforce' => false]);
    Http::fake(['*/v1/message/send-text*' => Http::response(['success' => false, 'error' => 'whatsapp_rejected'], 200)]);

    $owner = PublicApiFixtures::owner();
    $connection = PublicApiFixtures::connection($owner, Channel::WhatsappApiway, 'API Way');
    // Event::fake() also mutes the model hook that writes the public id.
    $connection->forceFill([
        'public_id' => 'conn_sendstatus',
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ])->save();

    $response = $this->withHeaders(['X-Api-Key' => PublicApiFixtures::key($owner)])->postJson('/api/v1/send-message', [
        'connection_id' => $connection->public_id,
        'phone' => '5511987654321',
        'message' => 'Oi',
    ]);

    expect($response->status())->toBeGreaterThanOrEqual(400)
        ->and(Message::count())->toBe(0);
    Http::assertSentCount(1);
});

// ── Rows stored before this ─────────────────────────────────────────────────

test('old rows are corrected from the answer stored with them, once, and nothing is sent', function () {
    Http::fake();
    $conversation = sendStatusConversation();

    $store = fn (array $meta, string $externalId = '') => $conversation->messages()->create([
        'external_id' => $externalId,
        'sender_type' => SenderType::Outgoing,
        'message_type' => MessageType::Document,
        'meta' => $meta,
    ]);

    $timedOut = $store(sendStatusTimeout('/chat/send/document') + ['filename' => 'Parte 1.pdf']);
    $beforeSending = $store(sendStatusTimeout('/user/check'));
    $refused = $store(sendStatusRejected());
    $accepted = $store(sendStatusAccepted(), '3EB0OK');
    $noId = $store(['success' => true]);
    $notOnWhatsapp = $store(['error' => 'not_found', 'message' => 'number not on whatsapp']);

    $this->artisan('apiway:repair-send-status --dry-run')
        ->expectsOutputToContain('[dry run] 3 marked as failed, 1 marked as unconfirmed.')
        ->assertSuccessful();
    expect($timedOut->fresh()->meta)->not->toHaveKey(ApiwaySendQueue::META_KEY);

    $this->artisan('apiway:repair-send-status')
        ->expectsOutputToContain('3 marked as failed, 1 marked as unconfirmed.')
        ->assertSuccessful();

    expect($timedOut->fresh()->meta)->toMatchArray(['filename' => 'Parte 1.pdf'])
        ->and($timedOut->fresh()->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('unconfirmed')
        ->and($timedOut->fresh()->error)->toBeNull()
        ->and($beforeSending->fresh()->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('failed')
        ->and($refused->fresh()->meta[ApiwaySendQueue::META_KEY])->toMatchArray(['status' => 'failed', 'error_code' => 'whatsapp_rejected'])
        ->and($refused->fresh()->error)->toBe('WhatsApp refused this message.')
        ->and($notOnWhatsapp->fresh()->error)->toBe('This contact is not on WhatsApp with this number.')
        ->and($accepted->fresh()->meta)->not->toHaveKey(ApiwaySendQueue::META_KEY)
        ->and($noId->fresh()->meta)->not->toHaveKey(ApiwaySendQueue::META_KEY);

    $this->artisan('apiway:repair-send-status')
        ->expectsOutputToContain('0 marked as failed, 0 marked as unconfirmed.');

    Http::assertNothingSent();
});
