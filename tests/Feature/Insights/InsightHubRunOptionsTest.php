<?php

use App\Exceptions\Insights\InsightReadingException;
use App\Jobs\RunInsightAuditReadings;
use App\Models\AiHubAgent;
use App\Models\AiHubKnowledge;
use App\Models\ConversationInsight;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Services\Insights\ConversationAnalyzer;
use App\Services\Insights\InsightAuditService;
use App\Services\Insights\InsightSchemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InsightFixtures;

uses(RefreshDatabase::class);

/**
 * The per-run settings the hub takes since Dec 2026: a JSON schema, effort,
 * max tokens, a neutral channel, and the stop reason that comes back.
 */
function hubOptionsSetup(): array
{
    $owner = InsightFixtures::owner();
    $setting = InsightFixtures::setting($owner);
    $agent = InsightFixtures::agent($owner);
    $conversation = InsightFixtures::conversation($owner, [
        ['customer', 'Quanto custa o plano mensal?', 0],
        [$agent->id, 'O mensal custa R$ 100.', 1],
        ['customer', 'Caro, vou pensar.', 3],
    ]);

    return [$owner, $setting, $conversation];
}

/**
 * @param  list<array{0: int, 1: array<string, mixed>}>  $replies  [status, body] per run call
 * @return array{0: ArrayObject<int, array<string, mixed>>} the run bodies sent, in order
 */
function fakeHubRuns(array $replies): array
{
    $sent = new ArrayObject;

    Http::fake([
        '*/agents*' => Http::response(['id' => 'hub-analyst-1', 'externalId' => 'x_insights_analyst']),
        '*/runs' => function (Request $request) use (&$replies, $sent) {
            $sent[] = $request->data();
            [$status, $body] = array_shift($replies) ?? [500, ['message' => 'no more replies']];

            return Http::response($body, $status);
        },
    ]);

    return [$sent];
}

function runReply(mixed $answer, ?string $stopReason = 'end_turn'): array
{
    return [201, [
        'id' => 'run-'.uniqid(), 'status' => 'COMPLETED', 'model' => 'gpt-4o-mini',
        'output' => array_filter([
            'message' => is_string($answer) ? $answer : json_encode($answer),
            'stopReason' => $stopReason,
            'usage' => ['inputTokens' => 1000, 'cachedInputTokens' => 0, 'outputTokens' => 200],
        ], fn ($value) => $value !== null),
        'providerCostUsd' => 0.001,
    ]];
}

test('a review asks for its schema, low effort, its token ceiling and a neutral channel', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([runReply(InsightFixtures::review())]);

    $result = app(ConversationAnalyzer::class)->read($conversation, $setting);

    expect($result['insight']->status)->toBe(ConversationInsight::STATUS_DONE)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['responseFormat']['type'])->toBe('json_schema')
        ->and($sent[0]['responseFormat']['name'])->toBe('conversation_review')
        ->and($sent[0]['responseFormat']['strict'])->toBeTrue()
        ->and($sent[0]['effort'])->toBe('low')
        ->and($sent[0]['maxTokens'])->toBe(8000)
        ->and($sent[0]['conversation']['channel'])->toBe('internal');
});

test('a review cut at its token limit is retried once with more room', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([
        runReply('{"customer_intent": "Compr', 'max_tokens'),
        runReply(InsightFixtures::review()),
    ]);

    $result = app(ConversationAnalyzer::class)->read($conversation, $setting);

    expect($result['insight']->status)->toBe(ConversationInsight::STATUS_DONE)
        ->and($sent)->toHaveCount(2)
        ->and($sent[1]['maxTokens'])->toBe(16000);
});

test('a refusal is not retried and the conversation is not read', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([runReply('I cannot help with that.', 'refusal')]);

    expect(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting))
        ->toThrow(RuntimeException::class, 'refused');

    expect($sent)->toHaveCount(1);
});

test('a model that refuses the per-run options is read without them, and the next run goes plain', function () {
    [$owner, $setting, $conversation] = hubOptionsSetup();
    $second = InsightFixtures::conversation($owner, [['customer', 'Vocês têm plano anual?', 0]]);

    [$sent] = fakeHubRuns([
        [400, ['message' => ['responseFormat is not supported for this model'], 'statusCode' => 400]],
        runReply(InsightFixtures::review()),
        runReply(InsightFixtures::review()),
    ]);

    app(ConversationAnalyzer::class)->read($conversation, $setting);
    app(ConversationAnalyzer::class)->read($second, $setting);

    expect($sent)->toHaveCount(3)
        ->and($sent[0])->toHaveKey('responseFormat')
        ->and($sent[1])->not->toHaveKey('responseFormat')
        ->and($sent[1])->not->toHaveKey('effort')
        ->and($sent[2])->not->toHaveKey('responseFormat');
});

test('a failed run with options is retried plain, but only remembered for an hour', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([
        [201, ['id' => 'run-x', 'status' => 'FAILED', 'output' => null, 'error' => ['message' => 'schema rejected']]],
        runReply(InsightFixtures::review()),
    ]);

    app(ConversationAnalyzer::class)->read($conversation, $setting);

    expect($sent)->toHaveCount(2)
        ->and($sent[1])->not->toHaveKey('responseFormat');

    $this->travel(61)->minutes();
    expect(Cache::has('insights:hub-plain:OPENAI:gpt-4o-mini'))->toBeFalse();
});

test('with run options switched off the hub gets the request it got before', function () {
    config(['insights.hub.run_options' => false]);
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([runReply(InsightFixtures::review())]);

    app(ConversationAnalyzer::class)->read($conversation, $setting);

    expect($sent[0])->not->toHaveKey('responseFormat')
        ->and($sent[0])->not->toHaveKey('effort')
        ->and($sent[0])->not->toHaveKey('maxTokens');
});

test('every schema follows strict mode: all properties required, no extra ones', function () {
    $check = function (array $node) use (&$check) {
        if (($node['type'] ?? null) === 'object') {
            expect($node['additionalProperties'])->toBeFalse()
                ->and($node['required'])->toBe(array_keys($node['properties']));
        }

        foreach ($node['properties'] ?? [] as $child) {
            $check($child);
        }

        if (isset($node['items'])) {
            $check($node['items']);
        }

        foreach ($node['anyOf'] ?? [] as $child) {
            $check($child);
        }
    };

    foreach ([InsightSchemas::review(), InsightSchemas::auditReport(), InsightSchemas::summary()] as $format) {
        expect($format['name'])->toMatch('/^[a-z_]+$/');
        $check($format['schema']);
    }
});

/** The exception read() throws, for asserting on its kind and reason. */
function readingFailure(callable $read): InsightReadingException
{
    try {
        $read();
    } catch (InsightReadingException $e) {
        return $e;
    }

    throw new RuntimeException('Expected the reading to fail.');
}

test('with the schema, a reply that does not parse is not paid for twice, and not again within a day', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([runReply('not json at all')]);

    $first = readingFailure(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting));

    expect($first->kind)->toBe(InsightReadingException::CONTENT)
        ->and($first->reason)->toBe('unreadable_answer')
        ->and($sent)->toHaveCount(1)
        ->and(ConversationInsight::where('conversation_id', $conversation->id)->value('status'))->toBe(ConversationInsight::STATUS_FAILED);

    $again = readingFailure(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting));

    expect($again->reason)->toBe('unreadable_answer')
        ->and($sent)->toHaveCount(1);
});

test('a 429 is a "try later" on the provider clock', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    fakeHubRuns([[429, ['status' => 'FAILED', 'error' => ['code' => 'provider_rate_limited', 'retryAfterSeconds' => 45]]]]);

    $e = readingFailure(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting));

    expect($e->kind)->toBe(InsightReadingException::RETRY)
        ->and($e->retryAfter)->toBe(45);
});

test('no credits at the provider stops, and is never mistaken for a schema refusal', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([[201, ['id' => 'r', 'status' => 'FAILED', 'output' => null, 'error' => ['code' => 'provider_no_credits', 'message' => 'insufficient_quota']]]]);

    $e = readingFailure(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting));

    expect($e->kind)->toBe(InsightReadingException::STOP)
        ->and($e->reason)->toBe('provider_no_credits')
        ->and($sent)->toHaveCount(1);
});

test('a refusal reported as a failed run is a refusal, not a reason to drop the schema', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    [$sent] = fakeHubRuns([[201, [
        'id' => 'r', 'status' => 'FAILED', 'providerCostUsd' => 0.01,
        'output' => ['message' => '', 'stopReason' => 'refusal', 'usage' => ['inputTokens' => 900, 'outputTokens' => 5]],
        'error' => ['code' => 'provider_refusal', 'message' => 'refused'],
    ]]]);

    $e = readingFailure(fn () => app(ConversationAnalyzer::class)->read($conversation, $setting));

    expect($e->reason)->toBe('refused')
        ->and($sent)->toHaveCount(1)
        ->and(Cache::has('insights:hub-plain:OPENAI:gpt-4o-mini'))->toBeFalse();
});

test('an answer with an array where a word was expected is stored, not thrown after it was paid', function () {
    [, $setting, $conversation] = hubOptionsSetup();
    fakeHubRuns([runReply(InsightFixtures::review(['conversation_type' => ['sale'], 'confidence' => ['high']]))]);

    $result = app(ConversationAnalyzer::class)->read($conversation, $setting);

    expect($result['insight']->status)->toBe(ConversationInsight::STATUS_DONE)
        ->and($result['insight']->conversation_type->value)->toBe('other');
});

test('Analisar agora waits on a 429 instead of failing the conversation', function () {
    config(['queue.default' => 'database']);
    [$owner] = hubOptionsSetup();
    Queue::fake();

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', ['from' => now()->subDay()->format('Y-m-d\TH:i'), 'to' => now()->addMinute()->format('Y-m-d\TH:i')])
        ->assertCreated()
        ->json('data.id');

    Queue::fake();
    fakeHubRuns([[429, ['status' => 'FAILED', 'error' => ['code' => 'provider_rate_limited', 'retryAfterSeconds' => 40]]]]);

    app(InsightAuditService::class)->readNext($id);

    expect(InsightAuditConversation::where('insight_audit_id', $id)->value('status'))->toBe(InsightAuditConversation::PENDING)
        ->and(InsightAudit::find($id)->status)->toBe(InsightAudit::STATUS_RUNNING)
        ->and(InsightAudit::find($id)->failed)->toBe(0);

    Queue::assertPushed(RunInsightAuditReadings::class);
});

test('no credits at the provider stops the whole run with the reason', function () {
    config(['queue.default' => 'database']);
    [$owner] = hubOptionsSetup();
    InsightFixtures::conversation($owner, [['customer', 'Outra dúvida', 0]]);
    Queue::fake();

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', ['from' => now()->subDay()->format('Y-m-d\TH:i'), 'to' => now()->addMinute()->format('Y-m-d\TH:i')])
        ->assertCreated()
        ->json('data.id');

    fakeHubRuns([[201, ['id' => 'r', 'status' => 'FAILED', 'output' => null, 'error' => ['code' => 'provider_no_credits']]]]);

    app(InsightAuditService::class)->readNext($id);

    $audit = InsightAudit::find($id);

    expect($audit->status)->toBe(InsightAudit::STATUS_FAILED)
        ->and($audit->error)->toBe('provider_no_credits')
        ->and($audit->failed)->toBe(2)
        ->and(InsightAuditConversation::where('insight_audit_id', $id)->where('status', InsightAuditConversation::PENDING)->count())->toBe(0);
});

test('an analyst the hub refuses to update stops the run before it starts', function () {
    [$owner, $setting] = hubOptionsSetup();
    $setting->forceFill(['agent_hash' => 'stale'])->save();

    Http::fake([
        '*/agents/*' => Http::response(['message' => ['property externalId should not exist'], 'statusCode' => 400], 400),
        '*' => Http::response([], 500),
    ]);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/insights/audits', ['from' => now()->subDay()->format('Y-m-d\TH:i'), 'to' => now()->addMinute()->format('Y-m-d\TH:i')])
        ->assertStatus(502)
        ->assertJsonPath('code', 'insights_analyst_setup_failed');

    expect(InsightAudit::count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/runs'));
});

test('the agents knowledge is packed into at most 30 items', function () {
    [$owner, $setting, $conversation] = hubOptionsSetup();
    $bot = AiHubAgent::create([
        'ai_hub_tenant_id' => $owner->tenant->aiHubTenant->id, 'hub_agent_id' => 'bot', 'external_id' => 'bot',
        'name' => 'Sofia', 'status' => 'ACTIVE',
    ]);

    foreach (range(1, 34) as $i) {
        AiHubKnowledge::create(['ai_hub_agent_id' => $bot->id, 'hub_knowledge_id' => "k{$i}", 'title' => "Item {$i}", 'content' => str_repeat("Linha {$i}. ", 500)]);
    }

    fakeHubRuns([runReply(InsightFixtures::review())]);

    app(ConversationAnalyzer::class)->read($conversation, $setting);

    $posted = collect(Http::recorded())
        ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/knowledge'));

    expect($posted->count())->toBeGreaterThan(0)->toBeLessThanOrEqual(30)
        ->and($posted->every(fn ($pair) => mb_strlen($pair[0]['content']) <= 100000))->toBeTrue()
        ->and($posted->pluck(0)->map(fn ($request) => $request['content'])->implode(''))->toContain('## [Sofia] Item 34');
});
