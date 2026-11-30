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
use App\Services\Message\Apiway\ApiwaySendHttp;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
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

/** What a proxy in front of the core answers: it says nothing about the send. */
function sendStatusLost(): string
{
    return '<html>502 Bad Gateway</html>';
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

        /** @var list<string> */
        public array $keys = [];

        /** @var list<int|float> */
        public array $timeouts = [];
    };

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function ($request, array $options) use ($calls, $answers) {
            $calls->payloads[] = $request->data();
            $calls->keys[] = $request->header('Idempotency-Key')[0] ?? '';
            $calls->timeouts[] = $options['timeout'] ?? 0;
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
    'timeout before sending' => [fn () => sendStatusTimeout('/user/check'), 502, 'apiway_send_timeout'],
    'core could not reach the node' => [['error' => 'node_error', 'message' => 'node unreachable: Post "http://10.0.0.1:8080/chat/send/text": dial tcp 10.0.0.1:8080: i/o timeout'], 502, 'apiway_instance_offline'],
    // The upload comes before the message, so not even a lost answer there is open.
    'upload to WhatsApp failed' => [['error' => 'node_error', 'message' => 'failed to upload file: failed to execute request: Post "https://media-gru1-1.cdn.whatsapp.net/mms/document/x": unexpected EOF'], 502, 'apiway_instance_offline'],
    'number lookup lost its connection' => [['error' => 'node_error', 'message' => 'failed to check if users are on WhatsApp: failed to send usync query: websocket disconnected before info query returned response'], 502, 'apiway_instance_offline'],
    // Since 30 Nov 2026 the core cancels what it times out on.
    'timeout while sending' => [fn () => sendStatusTimeout('/chat/send/text'), 504, 'apiway_send_timeout'],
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

test('a send whose answer was lost is stored as unconfirmed, not as sent', function () {
    fakeSendStatusCore([sendStatusLost(), 502]);

    $message = (new MessageService)->sendDocument(sendStatusConversation(), ['media_url' => SEND_STATUS_MEDIA, 'message' => 'Parte 1'])->fresh();

    expect($message->external_id)->toBeNull()
        ->and($message->error)->toBeNull()
        ->and($message->attachment)->toEndWith('Figurinhas.pdf')
        ->and($message->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('unconfirmed')
        ->and((new MessageResource($message))->resolve()['meta']['send_queue']['status'])->toBe('unconfirmed');
});

test('the core\'s node address never leaves the server', function () {
    fakeSendStatusCore([['error' => 'node_error', 'message' => 'node unreachable: Post "http://185.14.238.35:8080/chat/send/text": unexpected EOF'], 502]);

    $message = (new MessageService)->sendMessage(sendStatusConversation(), ['message' => 'Oi'])->fresh();

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue()
        ->and(json_encode((new MessageResource($message))->resolve()))->not->toContain('185.14');
});

test('every kind of media stores a lost answer as unconfirmed', function (string $method, string $url) {
    fakeSendStatusCore([sendStatusLost(), 502]);

    $message = (new MessageService)->{$method}(sendStatusConversation(), ['media_url' => $url]);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue()
        ->and($message->external_id)->toBeNull();
})->with([
    ['sendImage', 'https://cdn.example.com/a.png'],
    ['sendAudio', 'https://cdn.example.com/a.mp3'],
    ['sendVideo', 'https://cdn.example.com/a.mp4'],
]);

test('a proxy page that turned the request away is a refusal', function () {
    fakeSendStatusCore(['<html>413 Request Entity Too Large</html>', 413]);

    expect(fn () => (new MessageService)->sendMessage(sendStatusConversation(), ['message' => 'Oi']))
        ->toThrow(UpstreamServiceException::class);
});

test('our own side giving up is unconfirmed, but never getting through is not', function () {
    $conversation = sendStatusConversation();

    Http::fake(['*/v1/message/*' => Http::sequence()
        ->pushFailedConnection('cURL error 28: Operation timed out after 75001 milliseconds with 0 bytes received')
        ->pushFailedConnection('cURL error 7: Failed to connect to whats-api.ipbr.pro port 443')]);

    expect(ApiwaySendQueue::isUnconfirmed((new MessageService)->sendMessage($conversation, ['message' => 'Oi'])->meta))->toBeTrue();

    expect(fn () => (new MessageService)->sendMessage($conversation, ['message' => 'Oi']))
        ->toThrow(UpstreamServiceException::class);
    expect(sendStatusOutgoing($conversation)->count())->toBe(1);
});

// ── Two attempts, one key ───────────────────────────────────────────────────

test('a file that fails by URL goes again as the file itself, with the same key', function (string $method, string $field, string $url, string $prefix) {
    $core = fakeSendStatusCore([sendStatusTimeout("/chat/send/{$field}"), 504], [sendStatusAccepted(), 200]);

    $message = (new MessageService)->{$method}(sendStatusConversation(), ['media_url' => $url]);

    expect($core->payloads)->toHaveCount(2)
        ->and($core->payloads[0][$field])->toBe($url)
        ->and($core->payloads[1][$field])->toBe($prefix.base64_encode('%PDF-1.4'))
        ->and($core->keys[0])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($core->keys[1])->toBe($core->keys[0])
        ->and($core->timeouts)->toBe([ApiwaySendHttp::TIMEOUT, ApiwaySendHttp::TIMEOUT])
        ->and($message->external_id)->toBe('3EB0OK')
        ->and($message->meta)->not->toHaveKey(ApiwaySendQueue::META_KEY);
})->with([
    ['sendDocument', 'document', SEND_STATUS_MEDIA, 'data:application/pdf;base64,'],
    ['sendDocument', 'document', 'https://cdn.example.com/Planilha.xlsx', 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;base64,'],
    ['sendVideo', 'video', 'https://cdn.example.com/a.mp4', 'data:video/mp4;base64,'],
    ['sendAudio', 'audio', 'https://cdn.example.com/a.mp3', 'data:audio/mpeg;base64,'],
]);

test('every message has a key of its own', function () {
    $core = fakeSendStatusCore([sendStatusAccepted(), 200]);
    $conversation = sendStatusConversation();

    (new MessageService)->sendMessage($conversation, ['message' => 'Um']);
    (new MessageService)->sendMessage($conversation, ['message' => 'Dois']);

    expect(array_unique($core->keys))->toHaveCount(2)
        ->and($core->keys)->not->toContain('');
});

test('a document an agent uploads goes inside the request, unless it is too big for it', function () {
    $core = fakeSendStatusCore([sendStatusAccepted(), 200]);
    $conversation = sendStatusConversation();

    (new MessageService)->sendDocument($conversation, ['document' => UploadedFile::fake()->createWithContent('Contrato.pdf', '%PDF-1.4 contrato')]);
    (new MessageService)->sendDocument($conversation, ['document' => UploadedFile::fake()->createWithContent('Catalogo.pdf', '%PDF-1.4'.str_repeat('x', 14_000_000))]);

    expect($core->payloads[0]['document'])->toBe('data:application/pdf;base64,'.base64_encode('%PDF-1.4 contrato'))
        ->and($core->payloads[0]['fileName'])->toBe('Contrato.pdf')
        ->and($core->payloads[1]['document'])->toStartWith('http')->toEndWith('Catalogo.pdf');
});

test('a PDF that times out both ways was not delivered, and says so', function () {
    $core = fakeSendStatusCore([sendStatusTimeout('/chat/send/document'), 504]);
    $conversation = sendStatusConversation();

    expect(fn () => (new MessageService)->sendDocument($conversation, ['media_url' => SEND_STATUS_MEDIA]))
        ->toThrow(UpstreamServiceException::class, 'O envio demorou demais e foi cancelado');

    expect($core->payloads)->toHaveCount(2)
        ->and(sendStatusOutgoing($conversation)->count())->toBe(0);
});

test('an earlier attempt still running means nobody knows yet', function () {
    $calls = 0;

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function () use (&$calls) {
            return ++$calls === 1
                ? throw new ConnectionException('cURL error 28: Operation timed out after 75001 milliseconds with 0 bytes received')
                : Http::response(['error' => 'idempotency_key_in_progress'], 409);
        },
    ]);

    $message = (new MessageService)->sendDocument(sendStatusConversation(), ['media_url' => SEND_STATUS_MEDIA]);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue();
});

test('a repeated answer to the first attempt is that message, sent once', function () {
    $calls = 0;

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function () use (&$calls) {
            return ++$calls === 1
                ? throw new ConnectionException('cURL error 28: Operation timed out after 75001 milliseconds with 0 bytes received')
                : Http::response(sendStatusAccepted(), 200, ['Idempotent-Replayed' => 'true']);
        },
    ]);
    $conversation = sendStatusConversation();

    expect((new MessageService)->sendDocument($conversation, ['media_url' => SEND_STATUS_MEDIA])->external_id)->toBe('3EB0OK')
        ->and(sendStatusOutgoing($conversation)->count())->toBe(1);
});

test('a refusal, or no connection, after a lost answer does not prove the customer got nothing', function (Closure $second) {
    $calls = 0;

    Http::fake([
        'cdn.example.com/*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        '*/v1/message/*' => function () use (&$calls, $second) {
            return ++$calls === 1 ? Http::response(sendStatusLost(), 502) : $second();
        },
    ]);

    $message = (new MessageService)->sendImage(sendStatusConversation(), ['media_url' => 'https://cdn.example.com/a.png']);

    expect(ApiwaySendQueue::isUnconfirmed($message->meta))->toBeTrue();
})->with([
    'refused' => [fn () => fn () => Http::response(sendStatusRejected(), 502)],
    'no connection' => [fn () => fn () => throw new ConnectionException('cURL error 7: Failed to connect to whats-api.ipbr.pro')],
]);

test('a message the core queued is still a queued message', function () {
    Http::fake(['*/v1/message/send-text*' => Http::response(['messageId' => 'cbb0de34', 'status' => 'queued'], 202)]);

    $message = (new MessageService)->sendMessage(sendStatusConversation(), ['message' => 'Oi']);

    expect($message->meta[ApiwaySendQueue::META_KEY]['status'])->toBe('queued')
        ->and($message->external_id)->toBe('cbb0de34');
});

// ── Time limits ─────────────────────────────────────────────────────────────

test('every job that sends outlasts one message and ends before the queue hands it to a second worker', function (string $job) {
    $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'];

    expect($timeout)->toBeGreaterThanOrEqual(ApiwaySendHttp::BUDGET + 60)
        ->and($timeout)->toBeLessThan(config('queue.connections.redis.retry_after'))
        ->and($timeout)->toBeLessThan(config('queue.connections.database.retry_after'));
})->with([
    App\Jobs\RunFlowMessageNode::class,
    App\Jobs\RunFlowTurn::class,
    App\Jobs\RunFlowIntervalNode::class,
    App\Jobs\RunFlowCallNode::class,
    App\Jobs\RunAiAgentTurn::class,
    App\Jobs\RunAiToolsPaymentBranch::class,
    App\Jobs\RunReservationConfirmedBranch::class,
    App\Jobs\AnnounceReservationDecision::class,
    App\Jobs\SendAiFollowUp::class,
    App\Jobs\CheckFlowReceipt::class,
    App\Jobs\GenerateFlowMedia::class,
    App\Jobs\SendIncidentNotice::class,
    App\Jobs\RunBroadcastJob::class,
    App\Jobs\RunIncidentOutreach::class,
]);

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
    $core = fakeSendStatusCore([sendStatusLost(), 502]);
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
    Http::fake(['*/v1/message/send-text*' => Http::response(sendStatusLost(), 502)]);
    $user = User::factory()->create();
    $conversation = sendStatusConversation($user);
    $user->connections()->attach($conversation->connection_id);

    $recipient = sendStatusRecipient($conversation, ['body' => 'Aviso'], 'text');
    app(BroadcastSender::class)->send($recipient->broadcast, $recipient);

    expect($recipient->fresh()->status)->toBe(RecipientStatus::Sent)
        ->and($recipient->fresh()->error)->toContain('did not confirm')
        ->and($conversation->fresh()->status)->toBe(ConversationStatus::Active);
});

test('a campaign batch whose sends turn slow gives the rest back for the next one', function () {
    Queue::fake();
    $user = User::factory()->create();
    $conversation = sendStatusConversation($user);
    $user->connections()->attach($conversation->connection_id);

    $first = sendStatusRecipient($conversation, ['body' => 'Aviso'], 'text');
    $rest = collect(range(1, 2))->map(fn (int $i) => BroadcastRecipient::create([
        'broadcast_id' => $first->broadcast_id,
        'contact_id' => $conversation->contact_id,
        'conversation_id' => $conversation->id,
        'address' => "thread-extra-{$i}",
        'status' => RecipientStatus::Pending,
    ]));
    $first->broadcast->update(['total_recipients' => 3, 'resolve_after' => false]);

    $sent = 0;
    Http::fake(['*/v1/message/send-text*' => function () use (&$sent) {
        $sent++;
        test()->travel(ApiwaySendHttp::BATCH_SECONDS)->seconds();

        return Http::response(sendStatusAccepted());
    }]);

    (new App\Jobs\RunBroadcastJob($first->broadcast_id))->handle(app(BroadcastSender::class));

    expect($sent)->toBe(1)
        ->and($first->fresh()->status)->toBe(RecipientStatus::Sent)
        ->and($rest->map(fn ($r) => $r->fresh()->status)->all())->toBe([RecipientStatus::Pending, RecipientStatus::Pending]);
    Queue::assertPushed(App\Jobs\RunBroadcastJob::class, 1);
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
