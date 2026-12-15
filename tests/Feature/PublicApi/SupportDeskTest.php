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
