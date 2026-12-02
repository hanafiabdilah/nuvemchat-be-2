<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Conversation\Type;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Jobs\AnalyzeConversationInsight;
use App\Models\AiHubProviderCredential;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\ContactInsight;
use App\Models\Conversation;
use App\Models\ConversationInsight;
use App\Models\ConversationInsightAgent;
use App\Models\CreditTransaction;
use App\Models\InsightReport;
use App\Models\InsightSetting;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiAgentHub\AiAgentHubConfig;
use App\Services\AiAgentHub\AiAgentHubService;
use App\Services\Insights\ConversationAnalyzer;
use App\Services\Insights\InsightAnalyst;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\CreditFixtures;

uses(RefreshDatabase::class);

/** A workspace owner who may read and manage the AI reports. */
function insightsOwner(): User
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    foreach (['insights.view', 'insights.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $owner = Role::findOrCreate('owner', 'web');
    $owner->givePermissionTo(['insights.view', 'insights.manage']);
    $user->assignRole($owner);

    return $user->fresh();
}

/** Reports switched on, on a key — rented or the workspace's own. */
function insightsSetting(User $owner, bool $rented = false, array $overrides = []): InsightSetting
{
    Setting::set(AiAgentHubConfig::KEY_TENANT_TOKEN, 'hub-tenant-token');

    $hubTenant = app(AiAgentHubService::class)->createTenant($owner->tenant);

    $credential = AiHubProviderCredential::create([
        'ai_hub_tenant_id' => $hubTenant->id,
        'hub_provider_credential_id' => 'hub-cred-'.uniqid(),
        'provider' => 'OPENAI',
        'name' => $rented ? 'Pingly — OPENAI (alugado)' : 'Minha chave',
        'status' => 'ACTIVE',
        'ai_token_pool_key_id' => $rented ? CreditFixtures::poolKey()->id : null,
    ]);

    $setting = InsightSetting::create(array_merge([
        'tenant_id' => $owner->tenant_id,
        'enabled' => true,
        'ai_hub_provider_credential_id' => $credential->id,
        'model' => 'gpt-4o-mini',
        'hub_agent_id' => 'hub-analyst-1',
        'agent_external_id' => config('app.name').'_'.$hubTenant->id.'_insights_analyst',
        'business_description' => 'Planos de proxy',
        'average_ticket_cents' => 15000,
    ], $overrides));

    // Fingerprint matches, so a run does not re-push the agent first.
    $setting->forceFill(['agent_hash' => (fn () => $this->fingerprint($setting->fresh('providerCredential')))->call(app(InsightAnalyst::class))])->save();
    $setting->forceFill(['enabled_at' => now()->subDay()])->save();

    return $setting->fresh('providerCredential');
}

function insightsAgent(User $owner, string $name = 'Ana'): User
{
    $agent = User::factory()->create(['name' => $name]);
    $agent->forceFill(['tenant_id' => $owner->tenant_id])->save();

    return $agent->fresh();
}

/** A resolved conversation: the customer asks, Ana answers, the customer goes quiet. */
function insightsConversation(User $owner, User $agent, string $phone = '5511999990000', ?ConversationStatus $status = ConversationStatus::Resolved): Conversation
{
    $connection = Connection::firstOrCreate(
        ['tenant_id' => $owner->tenant_id, 'name' => 'WhatsApp'],
        ['channel' => Channel::WhatsappApiway, 'status' => ConnectionStatus::Active, 'credentials' => []],
    );

    $contact = Contact::create([
        'tenant_id' => $owner->tenant_id, 'channel' => Channel::WhatsappApiway,
        'external_id' => $phone, 'name' => 'Cliente '.$phone, 'username' => $phone,
    ]);

    $conversation = Conversation::create([
        'contact_id' => $contact->id, 'connection_id' => $connection->id,
        'external_id' => $phone, 'status' => ConversationStatus::Active, 'user_id' => $agent->id,
    ]);

    $conversation->messages()->create([
        'sender_type' => SenderType::Incoming, 'message_type' => MessageType::Text,
        'body' => 'Quanto custa o plano mensal?', 'sent_at' => now(),
    ]);
    $conversation->messages()->create([
        'sender_type' => SenderType::Outgoing, 'message_type' => MessageType::Text,
        'sent_by_user_id' => $agent->id, 'body' => 'R$ 150 por mês.', 'sent_at' => now(),
    ]);
    $conversation->messages()->create([
        'sender_type' => SenderType::Incoming, 'message_type' => MessageType::Text,
        'body' => 'Achei caro, vou pensar.', 'sent_at' => now(),
    ]);

    if ($status === ConversationStatus::Resolved) {
        $conversation->forceFill(['status' => ConversationStatus::Resolved, 'resolved_at' => now()])->saveQuietly();
    }

    return $conversation->fresh();
}

/** What the analyst "wrote" for a conversation. */
function insightsAnswer(Conversation $conversation, User $agent, array $overrides = []): array
{
    $agentMessage = $conversation->messages()->where('sent_by_user_id', $agent->id)->value('id');

    return array_replace_recursive([
        'intent' => 'purchase',
        'outcome' => 'lost',
        'estimated_value' => '150.00',
        'lost_reason' => 'price',
        'lost_reason_detail' => 'Achou o plano caro e não houve contraproposta.',
        'summary' => 'Cliente perguntou o preço e desistiu.',
        'agents' => [
            [
                'user_id' => $agent->id, 'score' => 3, 'strengths' => ['clarity', 'nonsense'],
                'improvements' => [['area' => 'objection_handling', 'tip' => 'Ofereça o plano trimestral com desconto.', 'message_id' => $agentMessage]],
                'evidence' => [
                    ['message_id' => $agentMessage, 'quote' => 'R$ 150 por mês.'],
                    ['message_id' => 999999, 'quote' => 'invented'],
                ],
            ],
            // Somebody who never wrote in this thread.
            ['user_id' => 424242, 'score' => 1, 'strengths' => [], 'improvements' => [], 'evidence' => []],
        ],
        'customer' => ['tone' => 'informal', 'detail' => 'brief', 'interests' => ['plano mensal'], 'objections' => ['preço'], 'notes' => 'Sensível a preço.'],
    ], $overrides);
}

function fakeAnalystRun(array|string $answer, array $extra = []): void
{
    Http::fake([
        '*/agents*' => Http::response(['id' => 'hub-analyst-1', 'externalId' => 'x_insights_analyst']),
        '*/runs' => Http::response(array_merge([
            'id' => 'run-'.uniqid(), 'status' => 'COMPLETED', 'provider' => 'OPENAI', 'model' => 'gpt-4o-mini',
            'output' => ['message' => is_string($answer) ? $answer : json_encode($answer)],
        ], $extra)),
    ]);
}

test('resolving a conversation queues its analysis only when the reports are on', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $conversation = insightsConversation($owner, $agent, status: ConversationStatus::Active);

    Queue::fake();

    // Off: nothing queued.
    $conversation->update(['status' => ConversationStatus::Resolved]);
    Queue::assertNotPushed(AnalyzeConversationInsight::class);

    insightsSetting($owner);
    $conversation->update(['status' => ConversationStatus::Active]);
    $conversation->update(['status' => ConversationStatus::Resolved]);

    Queue::assertPushed(AnalyzeConversationInsight::class, fn ($job) => $job->conversationId === $conversation->id);
});

test('the analyst reading is checked before it is kept', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent));

    $insight = app(ConversationAnalyzer::class)->analyze($conversation);

    expect($insight->outcome)->toBe(Outcome::Lost)
        ->and($insight->lost_reason)->toBe(LostReason::Price)
        ->and($insight->estimated_value_cents)->toBe(15000)
        ->and($insight->outcome_source)->toBe('ai');

    // Only the attendant who wrote is reviewed; codes off the list and
    // evidence pointing at no message are dropped.
    $reviews = ConversationInsightAgent::where('conversation_insight_id', $insight->id)->get();
    expect($reviews)->toHaveCount(1)
        ->and($reviews[0]->user_id)->toBe($agent->id)
        ->and($reviews[0]->strengths)->toBe(['clarity'])
        ->and($reviews[0]->evidence)->toHaveCount(1)
        ->and($reviews[0]->messages_count)->toBe(1);

    $profile = ContactInsight::where('contact_id', $conversation->contact_id)->first();
    expect($profile->profile['tone'])->toBe('informal')
        ->and($profile->profile['objections'])->toBe(['preço'])
        ->and($profile->conversations_analyzed)->toBe(1);

    // The analyst agent runs with every handoff rule off — the transcript is
    // full of customers asking for a person.
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/runs')
        && str_contains($request['message']['content'], '#'.$conversation->messages()->first()->id.' [+0m] Customer: Quanto custa'));
});

test('a payment the platform recorded makes it a sale, whatever the chat looked like', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    Sale::create([
        'tenant_id' => $owner->tenant_id, 'connection_id' => $conversation->connection_id,
        'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
        'source' => Sale::SOURCE_RECEIPT, 'source_id' => 1, 'amount_cents' => 8990,
        'currency' => 'BRL', 'sold_at' => now(),
    ]);

    fakeAnalystRun(insightsAnswer($conversation, $agent));

    $insight = app(ConversationAnalyzer::class)->analyze($conversation);

    expect($insight->outcome)->toBe(Outcome::Won)
        ->and($insight->outcome_source)->toBe('ledger')
        ->and($insight->estimated_value_cents)->toBe(8990)
        ->and($insight->lost_reason)->toBeNull();
});

test('a conversation is not read twice when nothing new was said', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent));

    app(ConversationAnalyzer::class)->analyze($conversation);
    expect(app(ConversationAnalyzer::class)->analyze($conversation))->toBeNull();

    Http::assertSentCount(1);
});

test('nothing is read without an exchange, before the switch, or on a group', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $setting = insightsSetting($owner);

    fakeAnalystRun('{}');

    // Nobody answered.
    $silent = insightsConversation($owner, $agent, '5511000000001');
    $silent->messages()->where('sender_type', SenderType::Outgoing)->delete();
    expect(app(ConversationAnalyzer::class)->analyze($silent))->toBeNull();

    // Resolved before the reports were switched on.
    $old = insightsConversation($owner, $agent, '5511000000002');
    $old->forceFill(['resolved_at' => $setting->enabled_at->copy()->subHour()])->saveQuietly();
    expect(app(ConversationAnalyzer::class)->analyze($old->fresh()))->toBeNull();

    $group = insightsConversation($owner, $agent, '5511000000003');
    $group->forceFill(['type' => Type::Group])->saveQuietly();
    expect(app(ConversationAnalyzer::class)->analyze($group->fresh()))->toBeNull();

    Http::assertNothingSent();
});

test('a run on a rented key is charged to the balance, one on an own key is not', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner, rented: true);
    app(App\Services\Credits\CreditService::class)->adjust($owner->tenant, 5000, 'test');
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent), ['id' => 'run-paid', 'providerCostUsd' => 0.002]);

    app(ConversationAnalyzer::class)->analyze($conversation);

    expect(CreditTransaction::where('reference', 'insights:run-paid')->value('amount_cents'))->toBeLessThan(0);

    $own = insightsOwner();
    $ownAgent = insightsAgent($own);
    insightsSetting($own);
    $ownConversation = insightsConversation($own, $ownAgent, '5511000000009');

    fakeAnalystRun(insightsAnswer($ownConversation, $ownAgent));
    app(ConversationAnalyzer::class)->analyze($ownConversation);

    expect(CreditTransaction::where('tenant_id', $own->tenant_id)->count())->toBe(0);
});

test('the overview counts from the database and the ledger, not from the model', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);

    $lost = insightsConversation($owner, $agent, '5511000000010');
    fakeAnalystRun(insightsAnswer($lost, $agent));
    app(ConversationAnalyzer::class)->analyze($lost);

    $won = insightsConversation($owner, $agent, '5511000000011');
    Sale::create([
        'tenant_id' => $owner->tenant_id, 'connection_id' => $won->connection_id,
        'conversation_id' => $won->id, 'contact_id' => $won->contact_id,
        'source' => Sale::SOURCE_RECEIPT, 'source_id' => 2, 'amount_cents' => 20000,
        'currency' => 'BRL', 'sold_at' => now(),
    ]);
    fakeAnalystRun(insightsAnswer($won, $agent, ['outcome' => 'won']));
    app(ConversationAnalyzer::class)->analyze($won);

    $data = $this->actingAs($owner, 'sanctum')
        ->getJson('/api/insights/overview')
        ->assertOk()
        ->json('data');

    expect($data['totals']['analyzed'])->toBe(2)
        ->and($data['totals']['opportunities'])->toBe(2)
        ->and($data['totals']['won'])->toBe(1)
        ->and($data['totals']['lost'])->toBe(1)
        ->and($data['totals']['conversion_rate'])->toEqual(50.0)
        ->and($data['totals']['lost_value_cents'])->toBe(15000)
        ->and($data['totals']['recorded_sales_cents'])->toBe(20000)
        ->and($data['lost_reasons'][0]['reason'])->toBe('price')
        ->and($data['agents'][0]['user_id'])->toBe($agent->id)
        ->and($data['agents'][0]['improvements'][0]['area'])->toBe('objection_handling');

    $this->actingAs($owner, 'sanctum')
        ->getJson('/api/insights/opportunities?outcome=lost')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.conversation_id', $lost->id);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/insights/agents/{$agent->id}")
        ->assertOk()
        ->assertJsonPath('data.reviews.0.improvements.0.tip', 'Ofereça o plano trimestral com desconto.');

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/insights/contacts/{$lost->contact_id}")
        ->assertOk()
        ->assertJsonPath('data.profile.tone', 'informal')
        ->assertJsonPath('data.signals.messages', 2);
});

test('only the owner reads the reports, and an agent never sees an inbox they cannot open', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);

    $this->actingAs($agent, 'sanctum')->getJson('/api/insights/overview')->assertForbidden();

    // An attendant given the permission still only sees conversations of the
    // connections they have access to — here, none.
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);
    fakeAnalystRun(insightsAnswer($conversation, $agent));
    app(ConversationAnalyzer::class)->analyze($conversation);

    $agent->givePermissionTo('insights.view');

    $this->actingAs($agent->fresh(), 'sanctum')
        ->getJson('/api/insights/overview')
        ->assertOk()
        ->assertJsonPath('data.totals.analyzed', 0);
});

test('switching the reports on needs a key, and choosing one writes the analyst agent with handoff off', function () {
    $owner = insightsOwner();

    $this->actingAs($owner, 'sanctum')
        ->putJson('/api/insights/settings', ['enabled' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('enabled');

    Setting::set(AiAgentHubConfig::KEY_TENANT_TOKEN, 'hub-tenant-token');
    $hubTenant = app(AiAgentHubService::class)->createTenant($owner->tenant);
    $credential = AiHubProviderCredential::create([
        'ai_hub_tenant_id' => $hubTenant->id, 'hub_provider_credential_id' => 'hub-cred-own',
        'provider' => 'OPENAI', 'name' => 'Minha chave', 'status' => 'ACTIVE',
    ]);

    Http::fake(['*/agents' => Http::response(['id' => 'hub-analyst-9', 'externalId' => 'pingly_x_insights_analyst'], 201)]);

    $this->actingAs($owner, 'sanctum')
        ->putJson('/api/insights/settings/key', ['mode' => 'own', 'model' => 'gpt-4o-mini', 'provider_credential_id' => $credential->id])
        ->assertOk()
        ->assertJsonPath('data.configured', true);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/agents')
        && $request['handoffRules']['humanRequested'] === false
        && $request['handoffRules']['autoDetectHumanRequest'] === false
        && $request['providerCredentialId'] === 'hub-cred-own');

    $this->actingAs($owner, 'sanctum')
        ->putJson('/api/insights/settings', ['enabled' => true, 'business_description' => 'Proxies', 'average_ticket_cents' => 9900])
        ->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.business.average_ticket_cents', 9900);

    expect(InsightSetting::where('tenant_id', $owner->tenant_id)->value('enabled_at'))->not->toBeNull();
});

test('the written summary keeps only attendants who are in the figures, and is stored', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    $run = fn (array $answer) => [
        'id' => 'run-'.uniqid(), 'status' => 'COMPLETED', 'model' => 'gpt-4o-mini',
        'output' => ['message' => json_encode($answer)],
    ];

    Http::fake(['*/runs' => Http::sequence()
        ->push($run(insightsAnswer($conversation, $agent)))
        ->push($run([
            'headline' => 'Preço foi o maior motivo de perda.',
            'overview' => 'Uma oportunidade, perdida por preço.',
            'sales' => ['Ofertas sem alternativa de plano.'],
            'agents' => [
                ['user_id' => $agent->id, 'summary' => 'Clara, mas não contornou a objeção.', 'tips' => ['Ofereça o trimestral.']],
                ['user_id' => 777777, 'summary' => 'Inventado', 'tips' => []],
            ],
            'next_steps' => ['Criar um roteiro de objeções de preço.'],
        ])),
    ]);

    app(ConversationAnalyzer::class)->analyze($conversation);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/summaries')
        ->assertCreated()
        ->assertJsonPath('data.content.headline', 'Preço foi o maior motivo de perda.')
        ->assertJsonCount(1, 'data.content.agents');

    expect(InsightReport::where('tenant_id', $owner->tenant_id)->count())->toBe(1);

    $this->actingAs($owner, 'sanctum')->getJson('/api/insights/summaries')->assertOk()->assertJsonCount(1, 'data');
});

test('the sweep queues only unread conversations resolved since the reports were switched on', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $setting = insightsSetting($owner);

    $fresh = insightsConversation($owner, $agent, '5511000000020');
    $before = insightsConversation($owner, $agent, '5511000000021');
    $before->forceFill(['resolved_at' => $setting->enabled_at->copy()->subHour()])->saveQuietly();

    Queue::fake();

    $this->artisan('insights:sweep')->assertSuccessful();

    Queue::assertPushed(AnalyzeConversationInsight::class, 1);
    Queue::assertPushed(AnalyzeConversationInsight::class, fn ($job) => $job->conversationId === $fresh->id);
});
