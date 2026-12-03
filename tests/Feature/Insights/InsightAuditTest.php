<?php

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Models\AiHubAgent;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Services\Insights\ConversationMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\InsightFixtures as F;

uses(RefreshDatabase::class);

/** A period around "now" in the workspace's clock, as the page sends it. */
function auditPeriod(int $hoursBack = 24): array
{
    $tz = 'UTC';

    return [
        'from' => now($tz)->subHours($hoursBack)->format('Y-m-d\TH:i'),
        'to' => now($tz)->addMinute()->format('Y-m-d\TH:i'),
    ];
}

test('the preview counts what will be read and spends nothing', function () {
    $owner = F::owner();
    $agent = F::agent($owner);
    F::setting($owner);

    F::conversation($owner, [['customer', 'Oi, quanto custa?', 0], [$agent->id, 'R$ 100', 5]]);
    F::conversation($owner, [['customer', 'Alguém aí?', 0]]);
    // Outside the period, a group and e-mail: never read.
    F::conversation($owner, [['customer', 'Antigo', 0]], ['start' => now()->subDays(5)]);
    F::conversation($owner, [['customer', 'Grupo', 0]], ['type' => 'group']);
    F::conversation($owner, [['customer', 'E-mail', 0]], ['channel' => Channel::Email]);

    Http::fake();

    $data = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits/preview', auditPeriod())
        ->assertOk()
        ->json('data');

    expect($data['found'])->toBe(2)
        ->and($data['to_read'])->toBe(2)
        ->and($data['over_cap'])->toBeFalse()
        ->and($data['blockers'])->toBe([])
        ->and($data['estimate']['seconds'])->toBeGreaterThan(0)
        ->and($data['estimate']['cost_usd'])->toBeGreaterThan(0);

    Http::assertNothingSent();
});

test('a run without the business described is refused before it starts', function () {
    $owner = F::owner();
    F::setting($owner, ['business_description' => null]);
    F::conversation($owner, [['customer', 'Oi', 0]]);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits/preview', auditPeriod())
        ->assertOk()
        ->assertJsonPath('data.blockers', ['business_missing']);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', auditPeriod())
        ->assertStatus(422)
        ->assertJsonPath('code', 'insights_business_missing');

    expect(InsightAudit::count())->toBe(0);
});

test('a run reads every conversation of the period, adds it up in code and writes the report', function () {
    $owner = F::owner();
    $agent = F::agent($owner);
    F::setting($owner);
    $bot = AiHubAgent::create([
        'ai_hub_tenant_id' => $owner->tenant->aiHubTenant->id, 'hub_agent_id' => 'bot', 'external_id' => 'bot',
        'name' => 'Sofia', 'status' => 'ACTIVE',
    ]);

    $lost = F::conversation($owner, [
        ['customer', 'Quanto custa o ISP?', 0],
        ["ai:{$bot->id}", 'Vou gerar o link de pagamento.', 1],
        ['customer', 'Ok, aguardo', 2],
    ], ['status' => ConversationStatus::Resolved]);
    $open = F::conversation($owner, [['customer', 'Tem plano anual?', 0], [$agent->id, 'Tem sim, R$ 900.', 10]]);
    $unanswered = F::conversation($owner, [['customer', 'Alguém aí?', 0]], ['status' => ConversationStatus::Pending]);

    $promise = $lost->messages()->where('sent_by_ai_hub_agent_id', $bot->id)->value('id');

    F::fakeHub(fn (int $id) => match ($id) {
        $lost->id => F::review([
            'lost_reason' => 'slow_or_no_reply',
            'issues' => [[
                'category' => 'promise_without_action', 'caused_by' => 'ai_agent', 'severity' => 'high',
                'message_ids' => ["m_{$promise}"], 'quote' => 'Vou gerar o link de pagamento',
                'what_should_have_happened' => 'Enviar o link na mesma mensagem.',
            ]],
        ]),
        $open->id => F::review(['outcome' => 'open', 'lost_reason' => 'none', 'estimated_value' => 900,
            'suggested_follow_up' => 'Oi! Ainda quer o plano anual? Posso enviar o link agora.']),
        default => F::review(['conversation_type' => 'other', 'outcome' => 'not_a_sale', 'lost_reason' => 'none']),
    }, [
        'summary' => ['3 conversas lidas, 1 venda perdida.'],
        'lost_sales' => 'Uma venda perdida por promessa sem ação (conversa '.$lost->id.').',
        'top_actions' => [
            ['action' => 'Enviar o link na mesma mensagem.', 'why' => 'Promessa sem ação.', 'conversation_ids' => [$lost->id, 999999]],
        ],
        'ai_agent' => ['text' => 'Promete e não envia.', 'fixes' => [
            ['change' => 'Sempre envie o link de pagamento junto com a confirmação.', 'why' => 'x', 'conversation_ids' => [$lost->id]],
        ]],
    ]);

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', auditPeriod())
        ->assertCreated()
        ->json('data.id');

    $audit = InsightAudit::find($id);

    expect($audit->status)->toBe(InsightAudit::STATUS_DONE)
        ->and($audit->to_read)->toBe(3)
        ->and($audit->done)->toBe(3)
        ->and($audit->cost_usd)->toEqual(0.004)
        ->and($audit->input_tokens)->toBe(4000)
        ->and($audit->totals['outcomes'])->toBe(['won' => 0, 'lost' => 1, 'open' => 1, 'not_a_sale' => 1])
        ->and($audit->totals['values']['lost_cents'])->toBe(10000)
        ->and($audit->totals['recover_now'][0]['conversation_id'])->toBe($open->id)
        ->and($audit->totals['ai_agent'][0]['category'])->toBe('promise_without_action')
        ->and($audit->totals['ai_agent'][0]['examples'][0]['who'])->toBe('Sofia')
        ->and($audit->metrics['unanswered']['ids'])->toContain($unanswered->id)
        ->and($audit->report['ai_agent_fixes'][0]['text'])->toBe('Sempre envie o link de pagamento junto com a confirmação.')
        // Citations outside the run are dropped by code.
        ->and($audit->report['top_actions'][0]['conversation_ids'])->toBe([$lost->id]);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/insights/audits/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath("data.conversations.{$lost->id}.contact", $lost->contact->name);

    // The same period again: nothing changed, so nothing is paid for twice.
    Http::fake(['*' => Http::response(['id' => 'r', 'status' => 'COMPLETED', 'output' => ['message' => '{}']])]);
    $second = $this->actingAs($owner, 'sanctum')->postJson('/api/insights/audits', auditPeriod())->assertCreated()->json('data.id');

    expect(InsightAudit::find($second)->reused)->toBe(3);
    Http::assertSent(fn ($request) => str_starts_with((string) $request['message']['content'], 'PERIOD REPORT'));
    Http::assertNotSent(fn ($request) => str_starts_with((string) ($request['message']['content'] ?? ''), 'CONVERSATION REVIEW'));
});

test('a reading that fails is listed as not read and does not stop the run', function () {
    $owner = F::owner();
    F::setting($owner);
    $good = F::conversation($owner, [['customer', 'Oi', 0]]);
    $bad = F::conversation($owner, [['customer', 'Olá', 0]]);

    F::fakeHub(fn (int $id) => $id === $bad->id ? 'not json at all' : F::review(), ['summary' => ['ok']]);

    $id = $this->actingAs($owner, 'sanctum')->postJson('/api/insights/audits', auditPeriod())->assertCreated()->json('data.id');
    $audit = InsightAudit::find($id);

    expect($audit->status)->toBe(InsightAudit::STATUS_DONE)
        ->and($audit->done)->toBe(1)
        ->and($audit->failed)->toBe(1)
        ->and($audit->totals['not_read'][0])->toBe(['conversation_id' => $bad->id, 'reason' => 'unreadable_answer']);
});

test('one run per workspace, and never more conversations than the cap', function () {
    $owner = F::owner();
    F::setting($owner);
    F::conversation($owner, [['customer', 'Oi', 0]]);
    F::conversation($owner, [['customer', 'Olá', 0]]);

    $running = InsightAudit::create([
        'tenant_id' => $owner->tenant_id, 'status' => InsightAudit::STATUS_RUNNING,
        'period_from' => now()->subDay(), 'period_to' => now(), 'timezone' => 'UTC',
    ]);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', auditPeriod())
        ->assertStatus(409)
        ->assertJsonPath('code', 'insights_audit_running')
        ->assertJsonPath('audit_id', $running->id);

    $running->update(['status' => InsightAudit::STATUS_DONE]);
    config(['insights.max_conversations' => 1]);

    $this->actingAs($owner, 'sanctum')->postJson('/api/insights/audits', auditPeriod())->assertStatus(422);
    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits/preview', auditPeriod())
        ->assertJsonPath('data.over_cap', true);
});

test('the filters narrow the run: handled by AI or people, and only new leads', function () {
    $owner = F::owner();
    $agent = F::agent($owner);
    F::setting($owner);

    $byHuman = F::conversation($owner, [['customer', 'Oi', 0], [$agent->id, 'Olá!', 1]]);
    $silent = F::conversation($owner, [['customer', 'Oi', 0]]);
    $returning = F::conversation($owner, [['customer', 'Comprei mês passado', 0]], ['start' => now()->subDays(40)]);
    F::conversation($owner, [['customer', 'De novo', 0]], ['contact' => $returning->contact]);

    $preview = fn (array $filters) => $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits/preview', auditPeriod() + $filters)
        ->json('data.found');

    expect($preview(['handled_by' => 'human']))->toBe(1)
        ->and($preview(['only_new_leads' => true]))->toBe(2)
        ->and($preview([]))->toBe(3);
});

test('response times are measured by code', function () {
    $owner = F::owner();
    $agent = F::agent($owner);
    F::setting($owner);
    $bot = AiHubAgent::create([
        'ai_hub_tenant_id' => $owner->tenant->aiHubTenant->id, 'hub_agent_id' => 'bot', 'external_id' => 'bot',
        'name' => 'Sofia', 'status' => 'ACTIVE',
    ]);
    $start = now()->subHours(2);

    $conversation = F::conversation($owner, [
        ['customer', 'Quero falar com um atendente', 0],
        ["ai:{$bot->id}", 'Vou transferir.', 2],
        [$agent->id, 'Oi! Posso ajudar?', 45],
        ['customer', 'Sim', 50],
    ], ['start' => $start, 'handoff_at' => $start->copy()->addMinutes(3)]);

    $metrics = ConversationMetrics::for($conversation);

    expect($metrics['first_reply_seconds'])->toBe(120)
        ->and($metrics['first_reply_by'])->toBe('ai_agent')
        ->and($metrics['handoff_wait_seconds'])->toBe(42 * 60)
        ->and($metrics['handoff_unanswered'])->toBeFalse()
        ->and($metrics['unanswered'])->toBeTrue();

    expect(ConversationMetrics::spread([10, 20, 30, 40, 100]))->toBe(['count' => 5, 'median' => 30, 'p90' => 100]);
});

test('a cancelled run reads nothing more', function () {
    $owner = F::owner();
    F::setting($owner);
    F::conversation($owner, [['customer', 'Oi', 0]]);

    $audit = InsightAudit::create([
        'tenant_id' => $owner->tenant_id, 'status' => InsightAudit::STATUS_RUNNING,
        'period_from' => now()->subDay(), 'period_to' => now(), 'timezone' => 'UTC', 'to_read' => 1,
    ]);
    InsightAuditConversation::create(['insight_audit_id' => $audit->id, 'conversation_id' => 1, 'status' => 'pending']);

    $this->actingAs($owner, 'sanctum')->postJson("/api/insights/audits/{$audit->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($audit->fresh()->failed)->toBe(1);
});
