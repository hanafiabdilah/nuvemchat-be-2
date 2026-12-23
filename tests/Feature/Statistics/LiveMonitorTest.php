<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Live\LiveMonitor;
use App\Services\Messaging\ExpiredWindowResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/** @param list<string> $permissions */
function liveOwner(array $permissions = ['statistics.tenant.view', 'statistics.agents.view']): User
{
    $user = User::factory()->create(['name' => 'Owner']);
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    $role = Role::findOrCreate('owner', 'web');
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $user->assignRole($role);

    return $user->fresh();
}

function liveConnection(User $user, string $name = 'Vendas'): Connection
{
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id,
        'channel' => Channel::WhatsappOfficial,
        'name' => $name,
        'color' => '#22c55e',
        'status' => ConnectionStatus::Active,
    ]);

    $user->connections()->syncWithoutDetaching([$connection->id]);

    return $connection;
}

function liveConversation(Connection $connection, array $attributes = [], string $contactName = 'João Pereira'): Conversation
{
    $contact = Contact::create([
        'tenant_id' => $connection->tenant_id,
        'external_id' => '5511987654321',
        'name' => $contactName,
        'channel' => $connection->channel,
    ]);

    return Conversation::create(array_merge([
        'contact_id' => $contact->id,
        'connection_id' => $connection->id,
        'external_id' => $contact->external_id,
        'status' => ConversationStatus::Pending,
        'last_message_at' => now(),
    ], $attributes));
}

function liveMessage(Conversation $conversation, SenderType $sender, ?Carbon $at = null, array $attributes = []): Message
{
    $at ??= now();

    $message = Message::create(array_merge([
        'conversation_id' => $conversation->id,
        'sender_type' => $sender,
        'message_type' => MessageType::Text,
        'body' => 'segredo do cliente',
        'sent_at' => $at,
    ], $attributes));

    $message->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

    return $message->fresh();
}

/**
 * What the live monitor tells this person, everything at once — the same
 * engine the Back Office Live tab and the MCP get_live tool read (the tenant
 * page that used to front it is gone). Round-tripped through JSON so the
 * assertions see what goes on the wire.
 *
 * @param  array{scope?: string, after_id?: int}  $query
 * @return array<string, mixed>
 */
function liveRead(User $user, array $query = []): array
{
    $monitor = LiveMonitor::forUser($user, $query['scope'] ?? LiveMonitor::SCOPE_ALL);
    $events = $monitor->feed($query['after_id'] ?? null, LiveMonitor::FEED_LIMIT);

    return json_decode(json_encode([
        'cursor' => $monitor->cursorFor($events),
        'events' => $events,
        'pulse' => $monitor->pulse(),
        'status_updates' => $monitor->statusUpdates(),
        'activity' => $monitor->activity(),
        'agents' => $monitor->agents(),
    ]), true);
}

it('answers for a workspace with no traffic at all', function () {
    $user = liveOwner();

    $data = liveRead($user);

    expect($data['events'])->toBe([])
        ->and($data['pulse']['inbound_60s'])->toBe(0)
        ->and($data['pulse']['series'])->toHaveCount(15)
        // The roster still lists the owner, offline, rather than coming back
        // empty — "nobody is staffing this" is the answer, not the absence of one.
        ->and($data['agents'])->toHaveCount(1)
        ->and($data['agents'][0]['presence'])->toBe('offline');
});

it('never puts message content on the wire', function () {
    $user = liveOwner();
    $conversation = liveConversation(liveConnection($user));
    liveMessage($conversation, SenderType::Incoming);

    $body = json_encode(liveRead($user));

    expect($body)->not->toContain('segredo do cliente');
});

it('streams inbound and outbound with who sent them', function () {
    $user = liveOwner();
    $agent = User::factory()->create(['tenant_id' => $user->tenant_id, 'name' => 'Ana Souza']);
    $connection = liveConnection($user);
    $conversation = liveConversation($connection, ['user_id' => $agent->id, 'status' => ConversationStatus::Active]);

    liveMessage($conversation, SenderType::Incoming);
    liveMessage($conversation, SenderType::Outgoing, null, ['sent_by_user_id' => $agent->id]);

    $events = liveRead($user)['events'];

    expect($events)->toHaveCount(2)
        ->and($events[0]['direction'])->toBe('in')
        ->and($events[0]['actor'])->toBe(['kind' => 'contact', 'name' => 'João Pereira'])
        ->and($events[0]['status'])->toBeNull()
        ->and($events[0]['connection']['name'])->toBe('Vendas')
        ->and($events[0]['channel'])->toBe('whatsapp_official')
        // The tenant surface is not masked: this is the workspace's own customer.
        ->and($events[0]['contact']['handle'])->toBe('5511987654321')
        ->and($events[1]['direction'])->toBe('out')
        ->and($events[1]['actor'])->toBe(['kind' => 'agent', 'name' => 'Ana Souza'])
        ->and($events[1]['status'])->toBe('sent');
});

it('tells an automated reply apart from an agent and from an authorless one', function () {
    $user = liveOwner();
    $connection = liveConnection($user);
    $conversation = liveConversation($connection);
    $flow = Flow::create(['name' => 'Boas-vindas', 'tenant_id' => $user->tenant_id]);

    liveMessage($conversation, SenderType::Outgoing, null, ['sent_by_flow_id' => $flow->id]);
    liveMessage($conversation, SenderType::Outgoing);

    $events = liveRead($user)['events'];

    expect($events[0]['actor'])->toBe(['kind' => 'flow', 'name' => 'Boas-vindas'])
        ->and($events[1]['actor'])->toBe(['kind' => 'system', 'name' => null]);
});

it('leaves system notes out of the outbound lane', function () {
    $user = liveOwner();
    $conversation = liveConversation(liveConnection($user));

    liveMessage($conversation, SenderType::Outgoing, null, ['message_type' => MessageType::Info]);
    liveMessage($conversation, SenderType::Incoming);

    $events = liveRead($user)['events'];

    expect($events)->toHaveCount(1)
        ->and($events[0]['direction'])->toBe('in');
});

it('returns only what happened after the cursor', function () {
    $user = liveOwner();
    $conversation = liveConversation(liveConnection($user));

    $first = liveMessage($conversation, SenderType::Incoming);

    $cursor = liveRead($user)['cursor'];
    expect($cursor)->toBe($first->id);

    $second = liveMessage($conversation, SenderType::Outgoing);

    $delta = liveRead($user, ['after_id' => $cursor]);

    expect($delta['events'])->toHaveCount(1)
        ->and($delta['events'][0]['id'])->toBe($second->id)
        ->and($delta['cursor'])->toBe($second->id)
        ->and(liveRead($user, ['after_id' => $second->id])['events'])->toBe([]);
});

it('reports a receipt that landed after the row was drawn', function () {
    $user = liveOwner();
    $conversation = liveConversation(liveConnection($user));

    $sent = liveMessage($conversation, SenderType::Outgoing);
    $untouched = liveMessage($conversation, SenderType::Outgoing);

    // The customer read it a moment later. This edits the row rather than
    // creating one, so the keyset delta can never carry it.
    $sent->update(['read_at' => now()]);

    $data = liveRead($user, ['after_id' => $untouched->id]);

    expect($data['events'])->toBe([])
        ->and($data['status_updates'])->toBe([['id' => $sent->id, 'status' => 'read']])
        ->and(collect($data['status_updates'])->pluck('id'))->not->toContain($untouched->id);
});

it('hides the stream of connections an agent was not given', function () {
    $owner = liveOwner();
    $mine = liveConnection($owner, 'Minha');
    $theirs = liveConnection($owner, 'Outra');

    $agent = User::factory()->create(['tenant_id' => $owner->tenant_id, 'name' => 'Bruno']);
    $agent->assignRole(Role::findOrCreate('agent', 'web'));
    Role::findOrCreate('agent', 'web')->givePermissionTo(
        Permission::findOrCreate('statistics.tenant.view', 'web')
    );
    $agent->connections()->sync([$mine->id]);

    liveMessage(liveConversation($mine), SenderType::Incoming);
    liveMessage(liveConversation($theirs), SenderType::Incoming);

    $events = liveRead($agent->fresh())['events'];

    expect($events)->toHaveCount(1)
        ->and($events[0]['connection']['name'])->toBe('Minha');
});

it('does not let one viewer\'s cached counters answer another\'s question', function () {
    // The aggregates are cached for a few seconds so several open boards share
    // one computation. The key has to carry the connection scope, or the owner
    // warming it would hand an agent counts for inboxes they cannot see.
    $owner = liveOwner();
    $mine = liveConnection($owner, 'Minha');
    $theirs = liveConnection($owner, 'Outra');

    $agent = User::factory()->create(['tenant_id' => $owner->tenant_id, 'name' => 'Bruno']);
    $role = Role::findOrCreate('agent', 'web');
    $role->givePermissionTo(Permission::findOrCreate('statistics.tenant.view', 'web'));
    $agent->assignRole($role);
    $agent->connections()->sync([$mine->id]);

    liveMessage(liveConversation($mine), SenderType::Incoming);
    liveMessage(liveConversation($theirs), SenderType::Incoming);
    liveMessage(liveConversation($theirs), SenderType::Incoming);

    $ownerPulse = liveRead($owner)['pulse'];
    $agentPulse = liveRead($agent->fresh())['pulse'];

    expect($ownerPulse['inbound_window'])->toBe(3)
        ->and($agentPulse['inbound_window'])->toBe(1);
});

it('reads presence off the heartbeat and names what the agent is on', function () {
    $user = liveOwner();
    $agent = User::factory()->create(['tenant_id' => $user->tenant_id, 'name' => 'Carla']);
    $agent->forceFill(['last_seen_at' => now()])->save();

    $connection = liveConnection($user);
    $conversation = liveConversation($connection, ['user_id' => $agent->id, 'status' => ConversationStatus::Active]);
    liveMessage($conversation, SenderType::Outgoing, null, ['sent_by_user_id' => $agent->id]);

    $agents = collect(liveRead($user)['agents'])
        ->keyBy('name');

    expect($agents['Carla']['presence'])->toBe('active')
        ->and($agents['Carla']['open_conversations'])->toBe(1)
        ->and($agents['Carla']['handling']['contact'])->toBe('João Pereira')
        ->and($agents['Carla']['handling']['connection'])->toBe('Vendas')
        // Never signed in, so no heartbeat — offline, not "unknown".
        ->and($agents['Owner']['presence'])->toBe('offline')
        ->and($agents['Owner']['handling'])->toBeNull();
});

/* ------------------------------------------------------- the activity lane */

it('reports what agents did to conversations, newest first', function () {
    $owner = liveOwner();
    $agent = User::factory()->create(['tenant_id' => $owner->tenant_id, 'name' => 'Ana Souza']);
    $connection = liveConnection($owner);
    $agent->connections()->sync([$connection->id]);

    // Picked out of the queue…
    $accepted = liveConversation($connection, ['status' => ConversationStatus::Pending]);
    $this->actingAs($agent)->postJson("/api/conversations/{$accepted->id}/accept")->assertOk();

    // …taken over by somebody else…
    $held = liveConversation($connection, ['status' => ConversationStatus::Active, 'user_id' => $agent->id]);
    $owner->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('conversations.take-over', 'web'));
    $this->actingAs($owner)->postJson("/api/conversations/{$held->id}/take-over")->assertOk();

    // …and closed.
    $done = liveConversation($connection, ['status' => ConversationStatus::Active, 'user_id' => $owner->id]);
    $this->actingAs($owner)->postJson("/api/conversations/{$done->id}/resolve")->assertOk();

    $activity = collect(
        liveRead($owner)['activity']
    );

    $codes = $activity->pluck('code');

    expect($codes)->toContain('conversation_assigned')
        ->and($codes)->toContain('conversation_taken_over')
        // Closing a thread is a status change, and every status change now
        // writes its own note — nothing reads `resolved_at` for this any more.
        ->and($codes)->toContain('conversation_status_changed_by');

    $resolved = $activity->firstWhere('code', 'conversation_status_changed_by');
    expect($resolved['params']['by'])->toBe('Owner')
        ->and($resolved['params']['from_status'])->toBe('active')
        ->and($resolved['params']['to_status'])->toBe('resolved')
        ->and($resolved['conversation_id'])->toBe($done->id)
        ->and($resolved['contact']['name'])->toBe('João Pereira');

    $takenOver = $activity->firstWhere('code', 'conversation_taken_over');
    expect($takenOver['params'])->toBe(['from' => 'Ana Souza', 'to' => 'Owner']);

    // Newest first, so the row somebody is waiting for is where their eye is.
    $timestamps = $activity->pluck('at')->all();
    expect($timestamps)->toBe(collect($timestamps)->sortDesc()->values()->all());
});

it('shows a handoff as activity, because that is work arriving', function () {
    $owner = liveOwner();
    $connection = liveConnection($owner);

    liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'needs_human' => true,
        'handoff_reason' => 'ai_requested',
        'handoff_at' => now(),
    ]);

    $activity = liveRead($owner)['activity'];

    expect($activity)->toHaveCount(1)
        ->and($activity[0]['code'])->toBe('conversation_handoff')
        ->and($activity[0]['params']['reason'])->toBe('ai_requested');
});

it('counts an auto-closed thread once, and credits nobody for it', function () {
    $owner = liveOwner();
    $conversation = liveConversation(liveConnection($owner), ['status' => ConversationStatus::Active]);

    // The customer last wrote well outside the 24-hour window, so the real
    // resolver closes the thread: one note saying why, and — because it
    // suppresses the automatic one — no "active → resolved" underneath it.
    liveMessage($conversation, SenderType::Incoming, now()->subHours(30));

    expect(ExpiredWindowResolver::resolve($conversation->fresh()))->toBeTrue();

    $activity = liveRead($owner)['activity'];

    expect($activity)->toHaveCount(1)
        ->and($activity[0]['code'])->toBe('messaging_window_expired')
        ->and($activity[0]['params']['hours'])->toBe(24);
});

it('keeps system notes out of the message lanes and in the activity one', function () {
    $owner = liveOwner();
    $conversation = liveConversation(liveConnection($owner), [
        'status' => ConversationStatus::Active,
        'user_id' => $owner->id,
    ]);

    $this->actingAs($owner)->postJson("/api/conversations/{$conversation->id}/resolve")->assertOk();

    $data = liveRead($owner);

    expect(collect($data['events'])->pluck('message_type'))->not->toContain('info')
        ->and($data['activity'])->toHaveCount(1);
});

/* --------------------------------------------------------- chat vs e-mail */

it('measures chat and e-mail apart, and both together', function () {
    $owner = liveOwner();
    $chat = liveConnection($owner);
    $mail = Connection::create([
        'tenant_id' => $owner->tenant_id,
        'channel' => Channel::Email,
        'name' => 'Suporte',
        'status' => ConnectionStatus::Active,
    ]);
    $owner->connections()->syncWithoutDetaching([$mail->id]);

    liveMessage(liveConversation($chat), SenderType::Incoming);
    liveMessage(liveConversation($mail), SenderType::Incoming);
    liveMessage(liveConversation($mail), SenderType::Incoming);

    $read = fn (string $scope) => liveRead($owner, ['scope' => $scope]);

    $all = $read('all');
    $chatOnly = $read('chat');
    $mailOnly = $read('email');

    expect($all['events'])->toHaveCount(3)
        ->and($all['pulse']['inbound_window'])->toBe(3)
        ->and($chatOnly['events'])->toHaveCount(1)
        ->and($chatOnly['pulse']['inbound_window'])->toBe(1)
        ->and($chatOnly['events'][0]['channel'])->toBe('whatsapp_official')
        ->and($mailOnly['events'])->toHaveCount(2)
        ->and($mailOnly['pulse']['inbound_window'])->toBe(2)
        ->and($mailOnly['events'][0]['channel'])->toBe('email');
});

it('counts the queue and how long its oldest thread has waited', function () {
    $user = liveOwner();
    $connection = liveConnection($user);

    $pending = liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'last_message_at' => now()->subMinutes(20),
    ]);
    liveMessage($pending, SenderType::Incoming, now()->subMinutes(20));

    $active = liveConversation($connection, [
        'status' => ConversationStatus::Active,
        'user_id' => $user->id,
        'last_message_at' => now(),
    ]);
    liveMessage($active, SenderType::Incoming);

    $pulse = liveRead($user)['pulse'];

    expect($pulse['waiting'])->toBe(1)
        ->and($pulse['waiting_unassigned'])->toBe(1)
        ->and($pulse['active_conversations'])->toBe(1)
        ->and($pulse['oldest_waiting_seconds'])->toBeGreaterThanOrEqual(1190);
});

/*
 * The regression that made this board unreadable for a real workspace: it
 * reported 4,594 waiting where three threads were actually queued. Each row
 * below is one of the three ways a conversation can exist without being work
 * anybody can pick up.
 */
it('leaves out queue rows nobody can act on', function () {
    $user = liveOwner();
    $connection = liveConnection($user);

    // Real: someone wrote and is waiting.
    $real = liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'last_message_at' => now()->subMinutes(5),
    ]);
    liveMessage($real, SenderType::Incoming, now()->subMinutes(5));

    // A visitor who loaded the page with the widget on it and never typed.
    // The widget opens the conversation at session-open, so this row exists
    // before there is anything to answer.
    liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'last_message_at' => now()->subMinutes(5),
    ]);

    // A group the workspace removed: gone from the panel by definition.
    $removed = liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'last_message_at' => now()->subMinutes(5),
    ]);
    liveMessage($removed, SenderType::Incoming, now()->subMinutes(5));
    $removed->contact->update(['is_group' => true, 'group_removed_at' => now()]);

    // Untouched for weeks. Still in the inbox, still counted by the period
    // metrics in Statistics — but not news on a board about right now.
    $stale = liveConversation($connection, [
        'status' => ConversationStatus::Pending,
        'last_message_at' => now()->subDays(30),
    ]);
    liveMessage($stale, SenderType::Incoming, now()->subDays(30));

    $pulse = liveRead($user)['pulse'];

    expect($pulse['waiting'])->toBe(1)
        ->and($pulse['waiting_unassigned'])->toBe(1)
        // The oldest is the real one at ~5 minutes, not the 30-day row.
        ->and($pulse['oldest_waiting_seconds'])->toBeLessThan(3600);
});
