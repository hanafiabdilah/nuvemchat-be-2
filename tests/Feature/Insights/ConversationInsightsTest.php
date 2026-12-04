<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Conversation\Type;
use App\Enums\Insights\IssueCategory;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\ValueSource;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Jobs\AnalyzeConversationInsight;
use App\Models\AiHubProviderCredential;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\ContactInsight;
use App\Models\Conversation;
use App\Models\ConversationInsightAgent;
use App\Models\ConversationInsightIssue;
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

/** Reports on, on a key — rented or the workspace's own — with the business described. */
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

    // Agent and knowledge already in step, so a run does not push them first.
    $analyst = app(InsightAnalyst::class);
    $fresh = $setting->fresh(['providerCredential', 'tenant']);
    $setting->forceFill([
        'agent_hash' => (fn () => $this->fingerprint($fresh))->call($analyst),
        'knowledge_hash' => (fn () => $this->knowledgeHash($fresh))->call($analyst),
        'enabled_at' => now()->subDay(),
    ])->save();

    return $setting->fresh(['providerCredential', 'tenant']);
}

function insightsAgent(User $owner, string $name = 'Ana'): User
{
    $agent = User::factory()->create(['name' => $name]);
    $agent->forceFill(['tenant_id' => $owner->tenant_id])->save();

    return $agent->fresh();
}

function insightsConnection(User $owner, Channel $channel = Channel::WhatsappApiway): Connection
{
    return Connection::firstOrCreate(
        ['tenant_id' => $owner->tenant_id, 'name' => $channel->value],
        ['channel' => $channel, 'status' => ConnectionStatus::Active, 'credentials' => []],
    );
}

/** The customer asks, Ana answers, the customer goes quiet. Resolved unless told otherwise. */
function insightsConversation(User $owner, ?User $agent, string $phone = '5511999990000', ?ConversationStatus $status = ConversationStatus::Resolved, Channel $channel = Channel::WhatsappApiway): Conversation
{
    $connection = insightsConnection($owner, $channel);

    $contact = Contact::create([
        'tenant_id' => $owner->tenant_id, 'channel' => $channel,
        'external_id' => $phone, 'name' => 'Cliente '.$phone, 'username' => $phone,
    ]);

    $conversation = Conversation::create([
        'contact_id' => $contact->id, 'connection_id' => $connection->id,
        'external_id' => $phone, 'status' => ConversationStatus::Active, 'user_id' => $agent?->id,
    ]);

    $conversation->messages()->create([
        'sender_type' => SenderType::Incoming, 'message_type' => MessageType::Text,
        'body' => 'Quanto custa o plano mensal? Meu CPF é 123.456.789-09', 'sent_at' => now(),
    ]);

    if ($agent) {
        $conversation->messages()->create([
            'sender_type' => SenderType::Outgoing, 'message_type' => MessageType::Text,
            'sent_by_user_id' => $agent->id, 'body' => 'R$ 150 por mês.', 'sent_at' => now(),
        ]);
    }

    $conversation->messages()->create([
        'sender_type' => SenderType::Incoming, 'message_type' => MessageType::Text,
        'body' => 'Achei caro, vou pensar.', 'sent_at' => now(),
    ]);

    if ($status === ConversationStatus::Resolved) {
        $conversation->forceFill(['status' => ConversationStatus::Resolved, 'resolved_at' => now()])->saveQuietly();
    } elseif ($status !== null) {
        $conversation->forceFill(['status' => $status])->saveQuietly();
    }

    return $conversation->fresh();
}

/** What the analyst "wrote" for a conversation, in the brief's schema. */
function insightsAnswer(Conversation $conversation, ?User $agent, array $overrides = []): array
{
    $agentMessage = $agent ? $conversation->messages()->where('sent_by_user_id', $agent->id)->value('id') : null;
    $customerMessage = $conversation->messages()->where('sender_type', 'incoming')->orderByDesc('id')->value('id');

    return array_replace([
        'customer_intent' => 'Comprar o plano mensal',
        'conversation_type' => 'sale',
        'outcome' => 'lost',
        'lost_reason' => 'price',
        'estimated_value' => 150,
        'value_source' => 'said_in_chat',
        'resolved' => false,
        'customer_asked_for_human' => false,
        'handoff_done' => false,
        'issues' => array_values(array_filter([
            $agent ? [
                'category' => 'missed_sale', 'caused_by' => 'human', 'severity' => 'high',
                'message_ids' => ["m_{$customerMessage}"], 'quote' => 'achei caro',
                'what_should_have_happened' => 'Oferecer o plano trimestral com desconto.',
            ] : null,
            // A quote that is not in the message it cites: no proof, dropped.
            ['category' => 'tone', 'caused_by' => 'human', 'severity' => 'low',
                'message_ids' => ["m_{$customerMessage}"], 'quote' => 'something nobody said', 'what_should_have_happened' => 'x'],
            // A message that is not in this conversation: dropped.
            ['category' => 'wrong_fact', 'caused_by' => 'ai_agent', 'severity' => 'high',
                'message_ids' => ['m_999999'], 'quote' => 'R$ 150', 'what_should_have_happened' => 'x'],
        ])),
        'suggested_follow_up' => '',
        'sentiment_at_end' => 'negative',
        'summary' => 'Cliente perguntou o preço e desistiu.',
        'confidence' => 'high',
        'attendants' => array_values(array_filter([
            $agent ? ['user_id' => $agent->id, 'score' => 3, 'strengths' => ['clarity', 'nonsense'],
                'improvements' => [['area' => 'objection_handling', 'tip' => 'Ofereça o plano trimestral com desconto.', 'message_id' => "m_{$agentMessage}"]]] : null,
            ['user_id' => 424242, 'score' => 1, 'strengths' => [], 'improvements' => []],
        ])),
        'customer' => ['tone' => 'informal', 'detail' => 'brief', 'interests' => ['plano mensal'], 'objections' => ['preço'], 'notes' => 'Sensível a preço.'],
    ], $overrides);
}

function hubReply(array|string $answer, array $extra = []): array
{
    return array_merge([
        'id' => 'run-'.uniqid(), 'status' => 'COMPLETED', 'provider' => 'OPENAI', 'model' => 'gpt-4o-mini',
        'output' => ['message' => is_string($answer) ? $answer : json_encode($answer), 'usage' => ['inputTokens' => 1200, 'cachedInputTokens' => 900, 'outputTokens' => 300]],
        'providerCostUsd' => 0.0004,
    ], $extra);
}

function fakeAnalystRun(array|string $answer, array $extra = []): void
{
    Http::fake([
        '*/agents*' => Http::response(['id' => 'hub-analyst-1', 'externalId' => 'x_insights_analyst']),
        '*/runs' => Http::response(hubReply($answer, $extra)),
    ]);
}

test('resolving a conversation queues its analysis only when the reports are on', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $conversation = insightsConversation($owner, $agent, status: ConversationStatus::Active);

    Queue::fake();

    $conversation->update(['status' => ConversationStatus::Resolved]);
    Queue::assertNotPushed(AnalyzeConversationInsight::class);

    insightsSetting($owner);
    $conversation->update(['status' => ConversationStatus::Active]);
    $conversation->update(['status' => ConversationStatus::Resolved]);

    Queue::assertPushed(AnalyzeConversationInsight::class, fn ($job) => $job->conversationId === $conversation->id);
});

test('a reading is checked by code before it is kept', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent));

    $insight = app(ConversationAnalyzer::class)->analyze($conversation);

    expect($insight->outcome)->toBe(Outcome::Lost)
        ->and($insight->lost_reason)->toBe(LostReason::Price)
        ->and($insight->estimated_value_cents)->toBe(15000)
        ->and($insight->value_source)->toBe(ValueSource::SaidInChat)
        ->and($insight->outcome_source)->toBe('ai')
        ->and($insight->issues_dropped)->toBe(2)
        ->and($insight->input_tokens)->toBe(1200)
        ->and($insight->cached_input_tokens)->toBe(900);

    // Only the issue whose quote is really in the cited message survives, and
    // code names the person who held the thread.
    $issues = ConversationInsightIssue::where('conversation_insight_id', $insight->id)->get();
    expect($issues)->toHaveCount(1)
        ->and($issues[0]->category)->toBe(IssueCategory::MissedSale)
        ->and($issues[0]->user_id)->toBe($agent->id);

    // Only the attendant who wrote is reviewed; codes off the list are dropped.
    $reviews = ConversationInsightAgent::where('conversation_insight_id', $insight->id)->get();
    expect($reviews)->toHaveCount(1)
        ->and($reviews[0]->user_id)->toBe($agent->id)
        ->and($reviews[0]->strengths)->toBe(['clarity']);

    expect(ContactInsight::where('contact_id', $conversation->contact_id)->value('profile')['tone'])->toBe('informal');

    // The analyst read a masked transcript with message ids, times and roles.
    Http::assertSent(function ($request) use ($conversation) {
        if (! str_ends_with($request->url(), '/runs')) {
            return false;
        }

        $content = $request['message']['content'];
        $first = $conversation->messages()->orderBy('id')->value('id');

        return str_starts_with($content, 'CONVERSATION REVIEW')
            && str_contains($content, "[m_{$first}]")
            && str_contains($content, 'CUSTOMER: Quanto custa o plano mensal? Meu CPF é [CPF_1]')
            && ! str_contains($content, '123.456.789-09');
    });
});

test('the analyst agent carries the business and the agents rules, with handoff off', function () {
    $owner = insightsOwner();
    $setting = insightsSetting($owner, overrides: ['sale_definition' => 'Pix pago']);
    $hubTenant = $owner->tenant->aiHubTenant;
    $bot = App\Models\AiHubAgent::create([
        'ai_hub_tenant_id' => $hubTenant->id, 'hub_agent_id' => 'bot-1', 'external_id' => 'bot', 'name' => 'Sofia',
        'system_prompt' => 'Nunca prometa entrega no mesmo dia.', 'status' => 'ACTIVE',
    ]);
    App\Models\AiHubKnowledge::create(['ai_hub_agent_id' => $bot->id, 'hub_knowledge_id' => 'k1', 'title' => 'Preços', 'content' => 'Plano mensal: R$ 150.']);

    $agent = insightsAgent($owner);
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent));
    app(ConversationAnalyzer::class)->analyze($conversation);

    // The update never carries externalId: the hub refused the whole PATCH
    // over it on Dec 3, and every run went out on a stale prompt.
    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_contains($request['systemPrompt'], 'Nunca prometa entrega no mesmo dia.')
        && str_contains($request['systemPrompt'], 'A sale counts when: Pix pago')
        && $request['handoffRules']['autoDetectHumanRequest'] === false
        && ! array_key_exists('externalId', $request->data()));

    // Knowledge is packed into as few items as fit (the hub reads only 30).
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/agents/hub-analyst-1/knowledge')
        && $request['title'] === 'Workspace knowledge (1/1)'
        && str_contains($request['content'], "## [Sofia] Preços\nPlano mensal: R$ 150."));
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

test('an unchanged conversation reuses its reading; changing the business reads it again', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $setting = insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    fakeAnalystRun(insightsAnswer($conversation, $agent));

    app(ConversationAnalyzer::class)->analyze($conversation);
    $result = app(ConversationAnalyzer::class)->read($conversation, $setting->fresh(['providerCredential', 'tenant']));

    expect($result['reused'])->toBeTrue();
    Http::assertSentCount(1);

    $setting->update(['business_description' => 'Planos de proxy e VPN']);
    $result = app(ConversationAnalyzer::class)->read($conversation, $setting->fresh(['providerCredential', 'tenant']));

    expect($result['reused'])->toBeFalse();
});

test('nothing is read without the business described, before the switch, or on a group', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    $setting = insightsSetting($owner);

    fakeAnalystRun('{}');

    $old = insightsConversation($owner, $agent, '5511000000002');
    $old->forceFill(['resolved_at' => $setting->enabled_at->copy()->subHour()])->saveQuietly();
    expect(app(ConversationAnalyzer::class)->analyze($old->fresh()))->toBeNull();

    $group = insightsConversation($owner, $agent, '5511000000003');
    $group->forceFill(['type' => Type::Group])->saveQuietly();
    expect(app(ConversationAnalyzer::class)->analyze($group->fresh()))->toBeNull();

    $setting->update(['business_description' => null]);
    expect(app(ConversationAnalyzer::class)->analyze(insightsConversation($owner, $agent, '5511000000004')))->toBeNull();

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

test('the continuous overview counts from the database and the ledger', function () {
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

    $data = $this->actingAs($owner, 'sanctum')->getJson('/api/insights/overview')->assertOk()->json('data');

    expect($data['totals']['analyzed'])->toBe(2)
        ->and($data['totals']['opportunities'])->toBe(2)
        ->and($data['totals']['won'])->toBe(1)
        ->and($data['totals']['lost'])->toBe(1)
        ->and($data['totals']['lost_value_cents'])->toBe(15000)
        ->and($data['totals']['recorded_sales_cents'])->toBe(20000)
        ->and($data['lost_reasons'][0]['reason'])->toBe('price')
        ->and($data['agents'][0]['improvements'][0]['area'])->toBe('objection_handling');
});

test('only the owner reads the reports, and an agent never sees an inbox they cannot open', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);

    $this->actingAs($agent, 'sanctum')->getJson('/api/insights/overview')->assertForbidden();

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

test('switching the reports on needs a key and the business described', function () {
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

    $this->actingAs($owner, 'sanctum')
        ->putJson('/api/insights/settings', ['enabled' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('business_description');

    $this->actingAs($owner, 'sanctum')
        ->putJson('/api/insights/settings', ['enabled' => true, 'business_description' => 'Proxies', 'average_ticket_cents' => 9900])
        ->assertOk()
        ->assertJsonPath('data.enabled', true);
});

test('the continuous summary keeps only attendants who are in the figures, and is stored', function () {
    $owner = insightsOwner();
    $agent = insightsAgent($owner);
    insightsSetting($owner);
    $conversation = insightsConversation($owner, $agent);

    Http::fake(['*/runs' => Http::sequence()
        ->push(hubReply(insightsAnswer($conversation, $agent)))
        ->push(hubReply([
            'headline' => 'Preço foi o maior motivo de perda.',
            'overview' => 'Uma oportunidade, perdida por preço.',
            'sales' => ['Ofertas sem alternativa de plano.'],
            'agents' => [
                ['user_id' => $agent->id, 'summary' => 'Clara.', 'tips' => ['Ofereça o trimestral.']],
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
