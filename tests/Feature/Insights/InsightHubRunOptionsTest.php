<?php

use App\Models\ConversationInsight;
use App\Services\Insights\ConversationAnalyzer;
use App\Services\Insights\InsightSchemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
