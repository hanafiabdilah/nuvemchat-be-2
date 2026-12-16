<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Events\ConversationUpdated;
use App\Events\GroupRemoved;
use App\Events\MessageReceived;
use App\Jobs\SyncContactPhoto;
use App\Jobs\SyncGroupMetadata;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Webhook\Handlers\Chat\TelegramHandler;
use App\Services\Webhook\Handlers\Chat\WhatsappApiwayHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const RG_TG_GROUP_ID = -100555444333;
const RG_WA_GROUP_JID = '120363419920035031@g.us';

beforeEach(function () {
    Http::fake(); // photo / metadata lookups stay offline
});

function removeGroupUser(): User
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    return $user->fresh();
}

function removeGroupConnection(User $user, Channel $channel): Connection
{
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id,
        'channel' => $channel,
        'name' => $channel->value,
        'status' => ConnectionStatus::Active,
        'credentials' => $channel === Channel::Telegram
            ? ['token' => 'test-token']
            : ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);

    // Agents reach an inbox through connection_user; a fixture that skips
    // the grant describes an account the signup flow cannot produce.
    $user->connections()->syncWithoutDetaching([$connection->id]);

    return $connection;
}

function telegramRemoveGroupPayload(array $chatOverrides = [], int $messageId = 100): array
{
    return [
        'update_id' => 900000010,
        'message' => [
            'message_id' => $messageId,
            'from' => ['id' => 501001, 'is_bot' => false, 'first_name' => 'Alice', 'username' => 'alice'],
            'chat' => array_merge(['id' => RG_TG_GROUP_ID, 'title' => 'Time de Suporte', 'type' => 'supergroup'], $chatOverrides),
            'date' => 1754500000,
            'text' => 'Olá do grupo!',
        ],
    ];
}

function apiwayRemoveGroupPayload(string $messageId = 'MSG-1'): array
{
    return [
        'type' => 'Message',
        'event' => [
            'Info' => [
                'ID' => $messageId,
                'Chat' => RG_WA_GROUP_JID,
                'Sender' => '45148847243518@lid',
                'SenderAlt' => '555491094949:12@s.whatsapp.net',
                'PushName' => 'Ana',
                'IsFromMe' => false,
                'IsGroup' => true,
                'Timestamp' => '2026-08-11T10:00:00Z',
                'Type' => 'text',
            ],
            'Message' => ['conversation' => 'Oi pessoal'],
        ],
    ];
}

test('removing a group flags it and tells open panels to drop its threads', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $conversationId = Conversation::firstOrFail()->id;

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/groups/{$group->id}/remove")
        ->assertOk();

    expect($group->fresh()->isRemovedGroup())->toBeTrue();

    Event::assertDispatched(GroupRemoved::class, fn ($event) => $event->contactId === $group->id
        && in_array($conversationId, $event->conversationIds, true));
});

test('a telegram message from a removed group never reaches the inbox, but still renames it', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $group->update(['group_removed_at' => now()]);

    $messagesBefore = Message::count();

    // Same group, new message, and the title changed in the meantime.
    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload(['title' => 'Suporte Nível 2'], 101));

    expect(Message::count())->toBe($messagesBefore)
        // Identity keeps flowing: only the messages are dropped.
        ->and($group->fresh()->name)->toBe('Suporte Nível 2');
});

test('an api way message from a removed group is dropped while name and photo keep syncing', function () {
    Event::fake();
    Queue::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::WhatsappApiway);

    // Pre-flag the group before its first message ever arrives.
    $group = Contact::create([
        'tenant_id' => $user->tenant_id,
        'external_id' => RG_WA_GROUP_JID,
        'name' => '120363419920035031',
        'channel' => Channel::WhatsappApiway,
        'is_group' => true,
        'group_removed_at' => now(),
    ]);

    (new WhatsappApiwayHandler)->handle($connection, apiwayRemoveGroupPayload());

    expect(Message::count())->toBe(0)
        ->and(Conversation::count())->toBe(0);

    // The two lookups that keep a removed group correctly labelled still run.
    Queue::assertPushed(SyncGroupMetadata::class, fn ($job) => $job->contact->id === $group->id);
    Queue::assertPushed(SyncContactPhoto::class, fn ($job) => $job->contact->id === $group->id);
});

test('the notice group read by the back office is stored while removed, and stays off every panel', function () {
    Event::fake();
    Queue::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::WhatsappApiway);
    config(['services.support_desk.tenants' => [$user->tenant_id], 'services.support_desk.groups' => [RG_WA_GROUP_JID]]);

    (new WhatsappApiwayHandler)->handle($connection, apiwayRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $group->update(['group_removed_at' => now()]);
    Event::fake();

    (new WhatsappApiwayHandler)->handle($connection, apiwayRemoveGroupPayload('MSG-2'));

    expect(Message::where('external_id', 'MSG-2')->exists())->toBeTrue()
        ->and($group->fresh()->isRemovedGroup())->toBeTrue();
    Event::assertNotDispatched(MessageReceived::class);
    Event::assertNotDispatched(ConversationUpdated::class);
    $this->actingAs($user, 'sanctum')->getJson('/api/conversations')->assertOk()->assertJsonCount(0, 'data');

    // Another workspace with the same group keeps the plain rule.
    config(['services.support_desk.tenants' => [$user->tenant_id + 1]]);
    (new WhatsappApiwayHandler)->handle($connection, apiwayRemoveGroupPayload('MSG-3'));
    expect(Message::where('external_id', 'MSG-3')->exists())->toBeFalse();
});

test('a removed group disappears from the conversation list and comes back on restore', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();

    $this->actingAs($user, 'sanctum')->getJson('/api/conversations')->assertOk()->assertJsonCount(1, 'data');

    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();
    $this->actingAs($user, 'sanctum')->getJson('/api/conversations')->assertOk()->assertJsonCount(0, 'data');

    // Nothing was deleted — the thread and its messages are still on disk.
    expect(Conversation::count())->toBe(1)
        ->and(Message::count())->toBe(1);

    $this->actingAs($user, 'sanctum')->deleteJson("/api/groups/{$group->id}/remove")->assertOk();

    expect($group->fresh()->isRemovedGroup())->toBeFalse();
    $this->actingAs($user, 'sanctum')->getJson('/api/conversations')->assertOk()->assertJsonCount(1, 'data');
});

test('an agent who missed the broadcast is told to drop the thread by the next delta sync', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $conversation = Conversation::firstOrFail();

    // This agent's panel synced before the removal, so it holds the thread in
    // IndexedDB. The delta only ever adds rows — without removed_ids nothing
    // would ever take it off their list, not even a reload.
    $firstSync = $this->actingAs($user, 'sanctum')->getJson('/api/conversations')->assertOk();
    $lastSync = $firstSync->json('server_time');

    $this->travel(2)->seconds();
    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();

    $delta = $this->actingAs($user, 'sanctum')
        ->getJson('/api/conversations?since=' . urlencode($lastSync))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('removed_ids', [(string) $conversation->id]);

    // A restore takes it back off the list, and the thread returns through the
    // ordinary delta.
    $this->travel(2)->seconds();
    $this->actingAs($user, 'sanctum')->deleteJson("/api/groups/{$group->id}/remove")->assertOk();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/conversations?since=' . urlencode($delta->json('server_time')))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $conversation->id)
        ->assertJsonPath('removed_ids', []);
});

test('the removal list is the whole truth, not a delta, so a panel that synced past a removal still converges', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $conversation = Conversation::firstOrFail();

    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();

    // The cursor is already past the removal — the case of a panel that kept
    // syncing (and advancing it) while it still held the dead thread. Cutting
    // the list at `since` would hand it nothing here, forever.
    $this->travel(2)->seconds();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/conversations?since=' . urlencode(now()->toIso8601String()))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('removed_ids', [(string) $conversation->id]);

    // A first sync (epoch cursor) gets it too — the client has nothing to delete,
    // and the thread itself still must not come down.
    $this->actingAs($user, 'sanctum')
        ->getJson('/api/conversations?since=' . urlencode('1970-01-01T00:00:00Z'))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('removed_ids', [(string) $conversation->id]);
});

test('a restored group receives messages again', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();

    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();
    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload([], 101));
    expect(Message::count())->toBe(1);

    $this->actingAs($user, 'sanctum')->deleteJson("/api/groups/{$group->id}/remove")->assertOk();
    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload([], 102));

    expect(Message::count())->toBe(2);
});

test('the removed list only shows this tenant groups', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);
    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();
    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();

    $stranger = removeGroupUser();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/groups/removed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $group->id);

    $this->actingAs($stranger, 'sanctum')
        ->getJson('/api/groups/removed')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // And a stranger cannot remove someone else's group.
    $this->actingAs($stranger, 'sanctum')
        ->postJson("/api/groups/{$group->id}/remove")
        ->assertNotFound();
});

test('a private contact can never be removed as a group', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    $person = Contact::create([
        'tenant_id' => $user->tenant_id,
        'external_id' => '501001',
        'name' => 'Alice',
        'channel' => $connection->channel,
        'is_group' => false,
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/groups/{$person->id}/remove")
        ->assertNotFound();

    expect($person->fresh()->group_removed_at)->toBeNull();
});

test('messages already stored stay untouched while removed', function () {
    Event::fake();
    $user = removeGroupUser();
    $connection = removeGroupConnection($user, Channel::Telegram);

    (new TelegramHandler)->handle($connection, telegramRemoveGroupPayload());
    $group = Contact::where('is_group', true)->firstOrFail();

    $this->actingAs($user, 'sanctum')->postJson("/api/groups/{$group->id}/remove")->assertOk();

    expect(Message::where('sender_type', SenderType::Incoming)->where('message_type', MessageType::Text)->count())->toBe(1);
});
