<?php

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Flow\FlowRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\PublicApiFixtures as F;

/*
 * POST /v1/send-message with `type: template` and `assign_to`.
 *
 * A business can only write first on WhatsApp Official with an approved
 * template, and a salesperson's first message to a lost customer should come
 * back to that salesperson, not to the connection's menu. Before this the
 * public API sent neither.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.billing.enforce' => false]);
});

function templateApiConnection(User $owner, Channel $channel = Channel::WhatsappOfficial): Connection
{
    $connection = F::connection($owner, $channel, 'Canal '.$channel->value);
    $connection->update(['credentials' => $channel === Channel::WhatsappOfficial
        ? ['access_token' => 'tok', 'phone_number_id' => '111', 'business_account_id' => 'waba-1']
        : ['token' => 'tok', 'instance_id' => 'inst-1']]);

    return $connection;
}

function templateApiSend(User $owner, array $body)
{
    return test()->withHeaders(['X-Api-Key' => F::key($owner)])->postJson('/api/v1/send-message', $body);
}

function metaAccepted(string $id = 'wamid.TPL1', string $waId = '5511987654321'): void
{
    Http::fake(['graph.facebook.com/*' => Http::response([
        'messaging_product' => 'whatsapp',
        'contacts' => [['input' => $waId, 'wa_id' => $waId]],
        'messages' => [['id' => $id]],
    ])]);
}

function leadTemplate(array $extra = []): array
{
    return [
        'type' => 'template',
        'template' => [
            'name' => 'leads_casual_saiu_recente',
            'language' => 'pt_BR',
            'components' => [[
                'type' => 'body',
                'parameters' => [['type' => 'text', 'text' => 'Maria'], ['type' => 'text', 'text' => 'Taisa']],
            ]],
        ],
    ] + $extra;
}

it('sends an approved template to the Cloud API and records what the customer read', function () {
    metaAccepted();
    Cache::put('wa-templates:waba-1', [[
        'name' => 'leads_casual_saiu_recente',
        'language' => 'pt_BR',
        'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, tudo bem? {{2}} aqui.']],
    ]], 600);
    $owner = F::owner();
    $connection = templateApiConnection($owner);

    templateApiSend($owner, ['connection_id' => $connection->public_id, 'to' => '5511987654321'] + leadTemplate())
        ->assertCreated()
        ->assertJsonPath('data.message_id', fn ($id) => is_int($id));

    Http::assertSent(function (Request $request) {
        return str_ends_with($request->url(), '/111/messages')
            && $request['type'] === 'template'
            && $request['template']['name'] === 'leads_casual_saiu_recente'
            && $request['template']['language'] === ['code' => 'pt_BR']
            && $request['template']['components'][0]['parameters'][1]['text'] === 'Taisa';
    });

    $conversation = Conversation::where('connection_id', $connection->id)->sole();
    $message = $conversation->messages()->sole();

    expect($message->message_type)->toBe(MessageType::Template)
        ->and($message->body)->toBe('Oi Maria, tudo bem? Taisa aqui.')
        ->and($message->external_id)->toBe('wamid.TPL1')
        ->and($message->meta['template']['name'])->toBe('leads_casual_saiu_recente')
        // Nobody named: the thread waits in the queue, as every API send did.
        ->and($conversation->status)->toBe(ConversationStatus::Pending)
        ->and($conversation->user_id)->toBeNull();
});

it('falls back to the template name when its wording cannot be read', function () {
    metaAccepted();
    $owner = F::owner();
    $connection = templateApiConnection($owner);
    $connection->update(['credentials' => ['access_token' => 'tok', 'phone_number_id' => '111']]);

    templateApiSend($owner, ['connection_id' => $connection->public_id, 'to' => '5511987654321'] + leadTemplate())
        ->assertCreated();

    expect(Conversation::sole()->messages()->sole()->body)->toBe('leads_casual_saiu_recente');
});

it('opens the thread in the name of the user assign_to names, so the answer skips the flow', function () {
    metaAccepted();
    $owner = F::owner();
    $connection = templateApiConnection($owner);
    $taisa = F::agent($owner, $connection, 'taisa@example.com');

    templateApiSend($owner, ['connection_id' => $connection->public_id, 'to' => '5511987654321']
        + leadTemplate(['assign_to' => 'TAISA@example.com']))
        ->assertCreated()
        ->assertJsonPath('data.assigned_user_id', $taisa->id);

    $conversation = Conversation::where('connection_id', $connection->id)->sole();
    $messages = $conversation->messages()->orderBy('id')->get();

    expect($conversation->status)->toBe(ConversationStatus::Active)
        ->and($conversation->user_id)->toBe($taisa->id)
        ->and($messages)->toHaveCount(2)
        ->and($messages[0]->message_type)->toBe(MessageType::Info)
        ->and($messages[0]->meta['info']['code'])->toBe('conversation_assigned')
        ->and($messages[1]->message_type)->toBe(MessageType::Template)
        ->and($messages[1]->sent_by_user_id)->toBe($taisa->id);

    $conversation->messages()->create([
        'external_id' => 'IN-1',
        'sender_type' => SenderType::Incoming,
        'message_type' => MessageType::Text,
        'body' => 'Oi! Foi o preço.',
        'sent_at' => now()->addMinute(),
    ]);

    expect(FlowRunner::openIfFirst($conversation->fresh()))->toBeFalse();
});

it('accepts the user id as assign_to and picks up an unassigned pending thread', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['code' => 200, 'success' => true, 'data' => ['Details' => 'Sent', 'Id' => 'OUT-9', 'Timestamp' => 1792750986]]])]);
    $owner = F::owner();
    $connection = templateApiConnection($owner, Channel::WhatsappApiway);
    $taisa = F::agent($owner, $connection, 'taisa@example.com');

    $contact = Contact::createFromExternalData($connection, '5511987654321', 'Maria');
    $pending = Conversation::create([
        'contact_id' => $contact->id,
        'connection_id' => $connection->id,
        'external_id' => '5511987654321',
        'status' => ConversationStatus::Pending,
    ]);

    templateApiSend($owner, [
        'connection_id' => $connection->public_id,
        'phone' => '5511987654321',
        'message' => 'Oi Maria, tudo bem? Taisa aqui.',
        'assign_to' => (string) $taisa->id,
    ])->assertCreated();

    expect(Conversation::count())->toBe(1)
        ->and($pending->fresh()->status)->toBe(ConversationStatus::Active)
        ->and($pending->fresh()->user_id)->toBe($taisa->id);
});

it('leaves a thread another agent owns where it is, and does not sign the message as the assignee', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['code' => 200, 'success' => true, 'data' => ['Details' => 'Sent', 'Id' => 'OUT-10', 'Timestamp' => 1792750986]]])]);
    $owner = F::owner();
    $connection = templateApiConnection($owner, Channel::WhatsappApiway);
    $taisa = F::agent($owner, $connection, 'taisa@example.com');
    $other = F::agent($owner, $connection, 'outro@example.com');

    $contact = Contact::createFromExternalData($connection, '5511987654321', 'Maria');
    $open = Conversation::create([
        'contact_id' => $contact->id,
        'connection_id' => $connection->id,
        'external_id' => '5511987654321',
        'status' => ConversationStatus::Active,
        'user_id' => $other->id,
    ]);

    templateApiSend($owner, [
        'connection_id' => $connection->public_id,
        'phone' => '5511987654321',
        'message' => 'Oi',
        'assign_to' => 'taisa@example.com',
    ])->assertCreated();

    expect($open->fresh()->user_id)->toBe($other->id)
        ->and($open->messages()->sole()->sent_by_user_id)->toBeNull();
});

it('refuses an assign_to nobody in the workspace answers to, before sending anything', function () {
    metaAccepted();
    $owner = F::owner();
    $connection = templateApiConnection($owner);
    $stranger = F::agent(F::owner(), null, 'taisa@example.com');
    F::agent($owner, null, 'desativada@example.com')->forceFill(['deactivated_at' => now()])->save();

    foreach (['ninguem@example.com', (string) $stranger->id, 'desativada@example.com'] as $value) {
        templateApiSend($owner, ['connection_id' => $connection->public_id, 'to' => '5511987654321']
            + leadTemplate(['assign_to' => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('assign_to');
    }

    Http::assertNothingSent();
    expect(Conversation::count())->toBe(0);
});

it('refuses a template on API Way and a message next to a template', function () {
    Http::fake();
    $owner = F::owner();
    $apiway = templateApiConnection($owner, Channel::WhatsappApiway);
    $official = templateApiConnection($owner);

    templateApiSend($owner, ['connection_id' => $apiway->public_id, 'phone' => '5511987654321'] + leadTemplate())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type');

    templateApiSend($owner, ['connection_id' => $official->public_id, 'to' => '5511987654321']
        + leadTemplate(['message' => 'texto solto']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message');

    templateApiSend($owner, ['connection_id' => $official->public_id, 'to' => '5511987654321', 'type' => 'template'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('template');

    Http::assertNothingSent();
});

it('refuses assign_to on a channel whose sends are not filed here', function () {
    Http::fake();
    $owner = F::owner();
    $telegram = F::connection($owner, Channel::Telegram, 'Telegram');
    $telegram->update(['credentials' => ['bot_token' => 'x']]);
    F::agent($owner, null, 'taisa@example.com');

    templateApiSend($owner, [
        'connection_id' => $telegram->public_id,
        'chat_id' => '123',
        'message' => 'Oi',
        'assign_to' => 'taisa@example.com',
    ])->assertUnprocessable()->assertJsonValidationErrors('assign_to');

    Http::assertNothingSent();
});
