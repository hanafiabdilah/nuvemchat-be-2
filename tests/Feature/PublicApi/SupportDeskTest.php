<?php

use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\ApiKey;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ProactiveMessageFixtures as F;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.billing.enforce' => false, 'ai.proactive.enabled' => true, 'ai.contact_context.enabled' => true]);
});

function deskLine(array $scene, SenderType $sender, string $body, int $minutesAgo, array $extra = []): Message
{
    $message = new Message;
    $message->forceFill(array_merge([
        'conversation_id' => $scene['conversation']->id,
        'sender_type' => $sender,
        'message_type' => MessageType::Text,
        'body' => $body,
        'sent_at' => now()->subMinutes($minutesAgo),
    ], $extra))->save();

    return $message;
}

it('does not exist for a workspace that was not listed', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id + 1]]);

    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson('/api/v1/support-desk/conversations')->assertNotFound();
    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson('/api/v1/support-desk/conversations/'.$scene['conversation']->id)->assertNotFound();
});

it('says who wrote last and since when a handed-off customer waits', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $owner = User::where('tenant_id', $scene['tenant']->id)->firstOrFail();

    deskLine($scene, SenderType::Outgoing, 'Oi, sou da equipe', 300, ['sent_by_user_id' => $owner->id]);
    $last = deskLine($scene, SenderType::Incoming, 'meu proxy caiu', 30);
    $scene['conversation']->forceFill([
        'status' => ConversationStatus::Pending, 'needs_human' => true, 'handoff_at' => now()->subMinutes(20),
        'handoff_reason' => 'proxy offline', 'last_message_at' => now()->subMinutes(20),
    ])->save();

    $row = $this->withHeaders(['X-Api-Key' => $scene['key']])
        ->getJson('/api/v1/support-desk/conversations?hours=24')->assertOk()->assertJsonCount(1, 'data')->json('data.0');

    expect($row['status'])->toBe('pending')
        ->and($row['needs_human'])->toBeTrue()
        ->and($row['assigned'])->toBeFalse()
        ->and($row['last_customer_message_id'])->toBeGreaterThanOrEqual($last->id)
        ->and(strtotime($row['last_human_at']))->toBeLessThan(strtotime($row['handoff_at']))
        ->and($row)->not->toHaveKey('messages');
});

it('returns the last lines with their author, oldest first', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $owner = User::where('tenant_id', $scene['tenant']->id)->firstOrFail();

    deskLine($scene, SenderType::Incoming, 'meu proxy caiu', 10);
    deskLine($scene, SenderType::Outgoing, 'vou verificar', 5, ['sent_by_user_id' => $owner->id]);
    deskLine($scene, SenderType::Outgoing, 'nota interna do sistema', 4, ['message_type' => MessageType::Info]);

    $messages = $this->withHeaders(['X-Api-Key' => $scene['key']])
        ->getJson('/api/v1/support-desk/conversations/'.$scene['conversation']->id.'?messages=2')->assertOk()->json('data.messages');

    expect(array_column($messages, 'from'))->toBe(['customer', 'human'])
        ->and(array_column($messages, 'text'))->toBe(['meu proxy caiu', 'vou verificar']);
});

it('never shows an exclusive thread nor another workspace', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $scene['conversation']->forceFill(['exclusive_at' => now(), 'last_message_at' => now()])->save();
    $url = '/api/v1/support-desk/conversations';

    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson($url.'/'.$scene['conversation']->id)->assertNotFound();

    $scene['conversation']->forceFill(['exclusive_at' => null])->save();
    $user = User::factory()->create();
    $other = Tenant::create(['user_id' => $user->id]);
    [, $plain] = ApiKey::issue($other, 'outra', $user);
    config(['services.support_desk.tenants' => [$scene['tenant']->id, $other->id]]);

    $this->withHeaders(['X-Api-Key' => $plain])->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    $this->withHeaders(['X-Api-Key' => $plain])->getJson($url.'/'.$scene['conversation']->id)->assertNotFound();
});

it('reads only the conversations asked for', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $scene['conversation']->forceFill(['last_message_at' => now()])->save();
    $url = '/api/v1/support-desk/conversations?ids=';

    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson($url.$scene['conversation']->id)->assertOk()->assertJsonCount(1, 'data');
    $this->withHeaders(['X-Api-Key' => $scene['key']])->getJson($url.($scene['conversation']->id + 1))->assertOk()->assertJsonCount(0, 'data');
});

function deskReply($test, array $scene, array $body, string $idempotencyKey = 'ordem-1')
{
    return $test->withHeaders(['X-Api-Key' => $scene['key'], 'Idempotency-Key' => $idempotencyKey])
        ->postJson('/api/v1/support-desk/conversations/'.$scene['conversation']->id.'/messages', $body);
}

it('lets the team answer as a person, once, and keeps the thread in the queue', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $owner = User::where('tenant_id', $scene['tenant']->id)->firstOrFail();
    deskLine($scene, SenderType::Incoming, 'meu proxy caiu', 5);
    $scene['conversation']->forceFill(['status' => ConversationStatus::Pending, 'needs_human' => true, 'handoff_at' => now()->subMinutes(4)])->save();

    $first = deskReply($this, $scene, ['user_id' => $owner->id, 'text' => 'Boa noite! Qual proxy?'])->assertCreated()->json('data');
    $again = deskReply($this, $scene, ['user_id' => $owner->id, 'text' => 'Boa noite! Qual proxy?'])->assertOk()->json('data');

    expect($again['message_id'])->toBe($first['message_id'])
        ->and($again['duplicate'])->toBeTrue()
        ->and(Message::where('conversation_id', $scene['conversation']->id)->where('body', 'Boa noite! Qual proxy?')->count())->toBe(1)
        ->and(Message::find($first['message_id'])->sent_by_user_id)->toBe($owner->id)
        ->and($scene['conversation']->fresh()->status)->toBe(ConversationStatus::Pending);
});

it('takes the thread from the AI before a person answers in it', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    $owner = User::where('tenant_id', $scene['tenant']->id)->firstOrFail();
    deskLine($scene, SenderType::Incoming, 'oi?', 5);
    $scene['conversation']->forceFill(['status' => ConversationStatus::AiHandling])->save();

    deskReply($this, $scene, ['user_id' => $owner->id, 'text' => 'Oi! Aqui é da equipe.'])->assertCreated();

    $after = $scene['conversation']->fresh();
    expect($after->status)->toBe(ConversationStatus::Pending)->and((bool) $after->needs_human)->toBeTrue()
        ->and(\App\Models\FlowState::where('conversation_id', $after->id)->first()->status)->toBe(\App\Enums\Flow\FlowStateStatus::Stopped);
});

it('refuses a closed thread, a stranger, a missing key and a workspace that was not listed', function () {
    $scene = F::scenario();
    $owner = User::where('tenant_id', $scene['tenant']->id)->firstOrFail();
    $body = ['user_id' => $owner->id, 'text' => 'Olá'];
    deskReply($this, $scene, $body)->assertNotFound();

    config(['services.support_desk.tenants' => [$scene['tenant']->id]]);
    deskReply($this, $scene, ['user_id' => User::factory()->create()->id] + $body)->assertUnprocessable()->assertJsonPath('code', 'user_not_found');
    deskReply($this, $scene, $body, '')->assertUnprocessable();

    $scene['conversation']->forceFill(['status' => ConversationStatus::Resolved])->save();
    deskReply($this, $scene, $body)->assertConflict()->assertJsonPath('code', 'conversation_closed');
});

it('reads what people wrote in the named group, and no other group', function () {
    $scene = F::scenario();
    config(['services.support_desk.tenants' => [$scene['tenant']->id], 'services.support_desk.groups' => ['111@g.us']]);
    $connection = $scene['conversation']->connection;
    $group = \App\Models\Contact::create(['tenant_id' => $scene['tenant']->id, 'external_id' => '111@g.us', 'channel' => $connection->channel, 'name' => 'Avisos', 'is_group' => true]);
    $person = \App\Models\Contact::create(['tenant_id' => $scene['tenant']->id, 'external_id' => '5554999990000', 'channel' => \App\Enums\Connection\Channel::WhatsappApiway, 'name' => 'Pessoa']);
    $thread = \App\Models\Conversation::create(['contact_id' => $group->id, 'connection_id' => $connection->id, 'external_id' => '111@g.us', 'type' => \App\Enums\Conversation\Type::Group, 'status' => ConversationStatus::Active, 'last_message_at' => now()]);
    $old = deskLine(['conversation' => $thread], SenderType::Incoming, 'antiga', 60, ['contact_id' => $person->id]);
    deskLine(['conversation' => $thread], SenderType::Outgoing, 'aviso', 10);
    $headers = ['X-Api-Key' => $scene['key']];
    $url = '/api/v1/support-desk/groups/111@g.us/messages';

    $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.last_id', $old->id);

    $line = deskLine(['conversation' => $thread], SenderType::Incoming, 'ok', 1, ['contact_id' => $person->id, 'meta' => [
        'Message' => ['extendedTextMessage' => ['text' => 'ok', 'contextInfo' => ['stanzaID' => 'aviso-uuid', 'mentionedJID' => ['123456789012345@lid'], 'quotedMessage' => ['conversation' => 'aviso']]]],
    ]]);
    $row = $this->withHeaders($headers)->getJson($url.'?after='.$old->id)->assertOk()->assertJsonCount(1, 'data')->json('data.0');

    expect($row)->toMatchArray(['id' => $line->id, 'text' => 'ok', 'author_phone' => '5554999990000', 'quoted_id' => 'aviso-uuid', 'mentions' => ['123456789012345@lid'], 'quoted_text' => 'aviso']);
    $this->withHeaders($headers)->getJson('/api/v1/support-desk/groups/222@g.us/messages')->assertNotFound();
});
