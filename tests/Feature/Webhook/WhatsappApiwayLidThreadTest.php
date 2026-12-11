<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Flow\NodeType;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowEdge;
use App\Models\FlowState;
use App\Models\Message;
use App\Models\ParkedInboundMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Webhook\Handlers\Chat\WhatsappApiwayHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const LIDTHREAD_PHONE = '5511951040969';
const LIDTHREAD_LID = '206118743097413';

beforeEach(function () {
    config(['services.apiway.lid_threads' => true]);
    Event::fake();
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['id' => 'OUT-'.uniqid()]])]);
});

/** An API Way connection whose flow greets: start → message. */
function lidThreadConnection(): Connection
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    $flow = Flow::create(['tenant_id' => $tenant->id, 'name' => 'Greeter']);
    $start = $flow->nodes()->create(['type' => NodeType::Start, 'data' => null, 'position_x' => 0, 'position_y' => 0]);
    $hello = $flow->nodes()->create([
        'type' => NodeType::Message,
        'data' => ['body' => 'Olá! Como posso ajudar?', 'message_type' => 'text'],
        'position_x' => 200,
        'position_y' => 0,
    ]);
    FlowEdge::create(['source_node_id' => $start->id, 'target_node_id' => $hello->id, 'condition_value' => null]);

    return Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => Channel::WhatsappApiway,
        'name' => 'WhatsApp',
        'status' => ConnectionStatus::Active,
        'flow_id' => $flow->id,
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);
}

/** A customer message, addressed by @lid; `$withPhone` adds the number. */
function lidThreadIncoming(string $id, string $body, bool $withPhone = false, string $type = 'Message', bool $isGroup = false): array
{
    $payload = [
        'type' => $type,
        'event' => [
            'Info' => [
                'ID' => $id,
                'Chat' => $isGroup ? '120363000000000000@g.us' : LIDTHREAD_LID.'@lid',
                'Sender' => LIDTHREAD_LID.'@lid',
                'SenderAlt' => $withPhone ? LIDTHREAD_PHONE.'@s.whatsapp.net' : null,
                'PushName' => 'Lead do anúncio',
                'IsFromMe' => false,
                'IsGroup' => $isGroup,
                'Timestamp' => '2026-12-10T21:08:00-03:00',
                'Type' => 'text',
            ],
        ],
    ];

    // whatsmeow's UndecryptableMessage has no Message node at all.
    $payload['event'] += $type === 'Message'
        ? ['Message' => ['conversation' => $body]]
        : ['IsUnavailable' => false, 'UnavailableType' => '', 'DecryptFailMode' => ''];

    return $payload;
}

function lidThreadSentTo(): array
{
    return collect(Http::recorded())
        ->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $request) => isset($request->data()['phone']))
        ->map(fn (Request $request) => $request->data()['phone'])
        ->values()
        ->all();
}

test('a lead seen only by its lid gets a thread at once, and the flow greets it on the lid', function () {
    $connection = lidThreadConnection();

    (new WhatsappApiwayHandler)->handle($connection, lidThreadIncoming('AD01', 'Olá! Vi o anúncio'));

    $conversation = Conversation::sole();

    expect($conversation->external_id)->toBe(LIDTHREAD_LID.'@lid')
        ->and($conversation->contact->external_id)->toBe(LIDTHREAD_LID.'@lid')
        ->and($conversation->contact->lid)->toBe(LIDTHREAD_LID.'@lid')
        ->and($conversation->contact->name)->toBe('Lead do anúncio')
        ->and(Message::where('sender_type', SenderType::Incoming)->count())->toBe(1)
        ->and(FlowState::count())->toBe(1)
        ->and(Message::where('sender_type', SenderType::Outgoing)->count())->toBe(1)
        ->and(lidThreadSentTo())->toBe([LIDTHREAD_LID.'@lid'])
        ->and(ParkedInboundMessage::count())->toBe(0);
});

test('the lid thread moves to the number when it turns up, and the flow is not started twice', function () {
    $connection = lidThreadConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá! Vi o anúncio'));
    $handler->handle($connection, lidThreadIncoming('AD02', 'quero saber o preço', withPhone: true));

    $conversation = Conversation::sole();

    expect($conversation->external_id)->toBe(LIDTHREAD_PHONE)
        ->and(Contact::count())->toBe(1)
        ->and($conversation->contact->external_id)->toBe(LIDTHREAD_PHONE)
        ->and($conversation->contact->lid)->toBe(LIDTHREAD_LID.'@lid')
        ->and($conversation->messages()->where('sender_type', SenderType::Incoming)->count())->toBe(2)
        ->and(FlowState::count())->toBe(1);
});

test('a contact who already had the number takes the lid thread over', function () {
    $connection = lidThreadConnection();
    $existing = Contact::createFromExternalData($connection, LIDTHREAD_PHONE, 'Cliente antigo', LIDTHREAD_PHONE);
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá! Vi o anúncio'));
    $handler->handle($connection, lidThreadIncoming('AD02', 'oi', withPhone: true));

    $conversation = Conversation::sole();

    expect($conversation->contact_id)->toBe($existing->id)
        ->and($conversation->external_id)->toBe(LIDTHREAD_PHONE)
        ->and($existing->fresh()->lid)->toBe(LIDTHREAD_LID.'@lid')
        ->and(Contact::where('lid', LIDTHREAD_LID.'@lid')->count())->toBe(1)
        ->and($conversation->messages()->where('sender_type', SenderType::Incoming)->count())->toBe(2);
});

test('an address book entry naming the number moves the lid thread too', function () {
    $connection = lidThreadConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá! Vi o anúncio'));
    $handler->handle($connection, [
        'type' => 'Contact',
        'event' => [
            'JID' => LIDTHREAD_PHONE.'@s.whatsapp.net',
            'Action' => [
                'fullName' => 'Maria do anúncio',
                'pnJID' => LIDTHREAD_PHONE.'@s.whatsapp.net',
                'lidJID' => LIDTHREAD_LID.'@lid',
            ],
        ],
    ]);

    $conversation = Conversation::sole();

    expect($conversation->external_id)->toBe(LIDTHREAD_PHONE)
        ->and(Contact::count())->toBe(1)
        ->and($conversation->contact->external_id)->toBe(LIDTHREAD_PHONE)
        ->and($conversation->contact->name)->toBe('Maria do anúncio');
});

test('a stripped re-delivery of a stored message never opens a second thread', function () {
    $connection = lidThreadConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá', withPhone: true));
    // Same message again with only the lid, and a lid the contact never recorded.
    Contact::query()->update(['lid' => null]);
    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá'));

    expect(Conversation::count())->toBe(1)
        ->and(Message::where('sender_type', SenderType::Incoming)->count())->toBe(1);
});

test('with lid threads off a lid-only message still waits for the number', function () {
    config(['services.apiway.lid_threads' => false]);
    $connection = lidThreadConnection();

    (new WhatsappApiwayHandler)->handle($connection, lidThreadIncoming('AD01', 'Olá! Vi o anúncio'));

    expect(Conversation::count())->toBe(0)
        ->and(ParkedInboundMessage::count())->toBe(1);
});

test('a message WhatsApp could not decrypt opens the thread and the flow greets', function () {
    $connection = lidThreadConnection();

    (new WhatsappApiwayHandler)->handle($connection, lidThreadIncoming('AD01', '', withPhone: true, type: 'UndecryptableMessage'));

    $conversation = Conversation::sole();
    $placeholder = Message::where('sender_type', SenderType::Incoming)->sole();

    expect($conversation->external_id)->toBe(LIDTHREAD_PHONE)
        ->and($placeholder->external_id)->toBe('AD01')
        ->and($placeholder->body)->toBeNull()
        ->and($placeholder->meta['Undecryptable'] ?? null)->toBeTrue()
        ->and(FlowState::count())->toBe(1)
        ->and(Message::where('sender_type', SenderType::Outgoing)->count())->toBe(1);
});

test('the readable copy fills the placeholder in, without greeting again', function () {
    $connection = lidThreadConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', '', withPhone: true, type: 'UndecryptableMessage'));
    // The resent copy often comes stripped: only the lid, no PushName.
    $copy = lidThreadIncoming('AD01', 'Olá! Tenho interesse');
    $copy['event']['Info']['PushName'] = null;
    $handler->handle($connection, $copy);

    $message = Message::where('sender_type', SenderType::Incoming)->sole();

    expect(Conversation::count())->toBe(1)
        ->and($message->body)->toBe('Olá! Tenho interesse')
        ->and($message->message_type)->toBe(MessageType::Text)
        ->and($message->meta['Undecryptable'] ?? null)->toBeNull()
        ->and($message->meta['Info']['SenderAlt'])->toBe(LIDTHREAD_PHONE.'@s.whatsapp.net')
        ->and($message->meta['Info']['PushName'])->toBe('Lead do anúncio')
        ->and(Message::where('sender_type', SenderType::Outgoing)->count())->toBe(1);
});

test('an undecryptable message mid-conversation waits for its readable copy before the flow hears it', function () {
    $connection = lidThreadConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, lidThreadIncoming('AD01', 'Olá', withPhone: true));
    $handler->handle($connection, lidThreadIncoming('AD02', '', withPhone: true, type: 'UndecryptableMessage'));

    expect(Message::where('external_id', 'AD02')->value('body'))->toBeNull();

    $handler->handle($connection, lidThreadIncoming('AD02', 'segunda mensagem', withPhone: true));

    expect(Message::where('sender_type', SenderType::Incoming)->count())->toBe(2)
        ->and(Message::where('external_id', 'AD02')->value('body'))->toBe('segunda mensagem');
});

test('an undecryptable group message is still left out', function () {
    $connection = lidThreadConnection();

    (new WhatsappApiwayHandler)->handle($connection, lidThreadIncoming('AD01', '', withPhone: true, type: 'UndecryptableMessage', isGroup: true));

    expect(Message::count())->toBe(0);
});
